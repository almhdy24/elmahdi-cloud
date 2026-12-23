<?php
declare(strict_types=1);
// Per-user app data backup: put/list/get/delete, versions, optimistic concurrency, checksum, exact size and quota boundaries,
// failure safety, owner settings and stats, account deletion, environment restore.
// Runs on SQLite, or on MariaDB when database.default.* is set. No network.
use App\Cloud\{Control,Fault,Projects,AppBackup,Identity,Store,StoragePolicy,Db};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function refused(callable $f,string $code,?int $status=null):bool {
    try { $f(); return false; } catch (Fault $e) { return $e->getMessage()===$code && ($status===null || $e->getCode()===$status); }
}

$secret=str_repeat('k',64);
$root=sys_get_temp_dir().'/appbackup'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$control=Control::init($root.'control');
$projects=new Projects($control,$root,$secret);
$projects->handle('create',['project'=>'my-app','env'=>'prod','name'=>'My App']);
function v(Projects $projects): int { return $projects->find('my-app','prod')['version']; }
function base(Projects $projects): array { return ['project'=>'my-app','env'=>'prod','version'=>v($projects)]; }
$projects->handle('settings',base($projects)+['name'=>'My App','enabled'=>true,'quota'=>20,'services'=>['config','auth','database','storage']]);
$app=['edit'=>false,'name'=>'Demo','platform'=>'android','client'=>'com.example.my.app','origin'=>'','enabled'=>true,'scopes'=>['config.read','auth.start','backup.use'],
    'daily'=>100000,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false,'local_mb'=>20];
$publicKey=$projects->handle('application',base($projects)+['app'=>'demo']+$app)['secret'];
$projects->handle('application',base($projects)+['app'=>'plain']+['name'=>'Plain','client'=>'com.example.plain','scopes'=>['config.read']]+$app);
$projects->handle('application',base($projects)+['app'=>'shared1']+['name'=>'Shared 1','client'=>'com.example.s1','share_auth'=>true,'share_data'=>true]+$app);
$projects->handle('application',base($projects)+['app'=>'shared2']+['name'=>'Shared 2','client'=>'com.example.s2','share_auth'=>true,'share_data'=>true]+$app);
$p=$projects->find('my-app','prod');
$pid=$p['id'];
$demo=$projects->platform()->app($pid,'demo');

// ---- scopes ------------------------------------------------------------------------------------------------------
verify($projects->authorize($p,$publicKey,'backup','backup.use',$demo)==='public','public key holds backup.use');
verify(refused(fn()=>$projects->authorize($p,$publicKey,'backup','backup.use',$projects->platform()->app($pid,'plain')),'denied',403),'app without the scope');
verify(refused(fn()=>$projects->handle('issue',base($projects)+['app'=>'demo','kind'=>'server','scopes'=>['backup.use']]),'invalid_scope'),'server keys never hold backup.use');
$cfg=$projects->handle('issue',base($projects)+['app'=>'demo','kind'=>'public','scopes'=>['config.read']])['secret'];
verify(refused(fn()=>$projects->authorize($p,$cfg,'backup','backup.use',$demo),'denied',403),'a key without the scope');
echo "ok scopes\n";

$store=fn(string $slug='demo')=>$projects->storeFor($projects->find('my-app','prod'),$projects->platform()->app($pid,$slug),'data');
$bk=fn(?Db $db=null,string $slug='demo')=>new AppBackup($db ?? $control,$projects->find('my-app','prod'),fn(array $a)=>$projects->storeFor($projects->find('my-app','prod'),$a,'data'));
$call=function (string $part,string $user,array $in,?array $upload=null,string $slug='demo',?Db $db=null) use ($bk,$projects,$pid) {
    return $bk($db)->handle($part,$projects->platform()->app($pid,$slug),$user,$in,$upload);
};
function blob(int $n,string $seed='a'): string { return str_pad($seed,$n,chr(65+$n%26)); }
function put(callable $call,string $user,string $bytes,array $more=[],string $slug='demo',?Db $db=null): array {
    return $call('put',$user,['payload'=>base64_encode($bytes),'checksum'=>hash('sha256',$bytes)]+$more,null,$slug,$db);
}
$admin=function (string $action,array $in=[]) use ($control,$projects,$pid,$bk) {
    return $bk()->admin($action,$in+['project'=>'my-app','env'=>'prod'],$projects->platform());
};
$setting=fn(array $over=[])=>$admin('backup-settings',['app'=>'demo','version'=>v($projects)]+$over+['enabled'=>true,'max_bytes'=>1048576,'versions'=>3,'user_quota'=>5242880,'app_quota'=>20971520]);
$used=fn()=>(int)$control->one('SELECT coalesce(sum(bytes),0) n FROM app_backups WHERE pid=?',[$pid])['n'];
$blobs=fn(string $slug='demo')=>(int)$store($slug)->one("SELECT count(*) n FROM files WHERE subject LIKE 'bk:%'")['n'];

// ---- put, list, get ----------------------------------------------------------------------------------------------
$data="\x00\x01 opaque \xFF bytes \u{0639}";
$r=put($call,'u1',$data,['label'=>'before update']);
verify($r['backup']['version']===1 && $r['backup']['name']==='default' && $r['backup']['bytes']===strlen($data) && $r['backup']['checksum']===hash('sha256',$data) && $r['kept']===1,'first put');
$g=$call('get','u1',[]);
verify(base64_decode($g['backup']['payload'],true)===$data && $g['backup']['label']==='before update' && $g['backup']['version']===1,'get returns the exact bytes');
verify($call('list','u1',[])['backups'][0]['version']===1 && !isset($call('list','u1',[])['backups'][0]['payload']),'list has no payload');
verify($store()->one('SELECT public,folder,mime FROM files WHERE id=?',[$control->one('SELECT id FROM app_backups WHERE subject=?',['u1'])['id']])===['public'=>0,'folder'=>'_backups','mime'=>'application/octet-stream'],'private blob in _backups');
verify($call('list','u2',[])['backups']===[] && refused(fn()=>$call('get','u2',[]),'backup_not_found',404),'another account sees nothing');
verify(refused(fn()=>$call('get','u1',['name'=>'other']),'backup_not_found',404) && refused(fn()=>$call('get','u1',['version'=>9]),'backup_not_found',404),'unknown name and version');
verify($call('list','u1',['name'=>'default'])['limits']['used']===strlen($data),'used bytes in list');
verify(StoragePolicy::localUsage($store(),$projects->platform()->app($pid,'demo'))['bytes']>=strlen($data),'disk usage counts backups');

// validation
$bad=['name'=>['','..','a b','../x','a/b',str_repeat('a',65),'-x',5],'label'=>[str_repeat('l',65),"a\x07",5,"\xC3\x28"]];
foreach ($bad['name'] as $n) verify(refused(fn()=>put($call,'u1','x',['name'=>$n]),'invalid_backup'),'name '.json_encode($n));
foreach ($bad['label'] as $l) verify(refused(fn()=>put($call,'u1','x',['label'=>$l]),'invalid_backup'),'label '.json_encode($l));
verify(put($call,'u1','x',['name'=>str_repeat('a',64),'label'=>str_repeat("\u{0639}",64)])['backup']['version']===1,'64 character name and label');
verify(refused(fn()=>$call('put','u1',['payload'=>'eA==']),'invalid_backup'),'missing checksum');
foreach (['','xyz','ABC','G'.str_repeat('a',63),str_repeat('a',63),str_repeat('a',65),5] as $c) verify(refused(fn()=>$call('put','u1',['payload'=>'eA==','checksum'=>$c]),'invalid_backup'),'checksum '.json_encode($c));
verify(refused(fn()=>$call('put','u1',['payload'=>base64_encode('x'),'checksum'=>hash('sha256','y')]),'backup_checksum'),'checksum mismatch');
verify(refused(fn()=>$call('put','u1',['payload'=>base64_encode('x'),'checksum'=>strtoupper(hash('sha256','x'))]),'invalid_backup'),'upper case checksum');
foreach (['','!!!','eA','eA=','e A==',"eA==\n\n",'====',5,null] as $pl) verify(refused(fn()=>$call('put','u1',['payload'=>$pl,'checksum'=>hash('sha256','x')]),'invalid_backup') || refused(fn()=>$call('put','u1',['payload'=>$pl,'checksum'=>hash('sha256','x')]),'backup_checksum'),'payload '.json_encode($pl));
verify(refused(fn()=>$call('put','u1',['payload'=>base64_encode('x'),'checksum'=>hash('sha256','x'),'admin'=>1]),'invalid_input'),'unknown field');
verify(refused(fn()=>$call('nope','u1',[]),'unknown_action',404),'unknown part');
$before=$blobs();
verify(refused(fn()=>put($call,'u1','x',['name'=>'..']),'invalid_backup') && $blobs()===$before,'refused calls store nothing');
echo "ok put and get\n";

// ---- multipart upload ---------------------------------------------------------------------------------------------
$tmp=tempnam(sys_get_temp_dir(),'bku');
file_put_contents($tmp,"multipart\x00bytes");
clearstatcache();   // PHP 8.3 may keep a cached size for the file just written (C16)
$up=['name'=>'blob','tmp_name'=>$tmp,'size'=>filesize($tmp)];
verify($call('put','u3',['checksum'=>hash('sha256',"multipart\x00bytes"),'name'=>'mp'],$up)['backup']['bytes']===15,'multipart blob');
verify(refused(fn()=>$call('put','u3',['checksum'=>hash('sha256',"multipart\x00bytes"),'payload'=>'eA==','name'=>'mp2'],$up),'invalid_backup'),'payload and file together');
verify(refused(fn()=>$call('put','u3',['checksum'=>hash('sha256','x'),'name'=>'mp3'],$up),'backup_checksum'),'multipart checksum mismatch');
file_put_contents($tmp,'');
verify(refused(fn()=>$call('put','u3',['checksum'=>hash('sha256',''),'name'=>'mp4'],['size'=>0]+$up),'invalid_backup'),'empty file');
unlink($tmp);

// ---- size boundaries -----------------------------------------------------------------------------------------------
$one=blob(1048576);
verify(put($call,'u4',$one)['backup']['bytes']===1048576,'default limit: exactly 1 MiB');
verify(refused(fn()=>put($call,'u4',$one.'a'),'backup_too_large',413),'1 MiB + 1 byte');
$setting(['max_bytes'=>2000,'user_quota'=>10000]);
verify(put($call,'u5',blob(2000))['backup']['bytes']===2000 && refused(fn()=>put($call,'u5',blob(2001)),'backup_too_large',413),'configured limit 2000 / 2001');
verify(refused(fn()=>$setting(['max_bytes'=>5242881]),'invalid_limit') && refused(fn()=>$setting(['max_bytes'=>1023]),'invalid_limit'),'settings: max_bytes range');
$setting(['max_bytes'=>5242880,'user_quota'=>10485760,'app_quota'=>20971520]);
$five=blob(5242880);
verify(put($call,'u6',$five)['backup']['bytes']===5242880,'hard cap: exactly 5 MiB');
verify(refused(fn()=>put($call,'u6',$five.'a'),'backup_too_large',413),'hard cap + 1 byte');
verify(base64_decode($call('get','u6',[])['backup']['payload'],true)===$five,'5 MiB round trip');
$call('delete','u6',[]);
$setting();
echo "ok sizes\n";

// ---- versions ------------------------------------------------------------------------------------------------------
$control->query('DELETE FROM app_backups');$store()->query("DELETE FROM files WHERE subject LIKE 'bk:%'");
for ($i=1;$i<=5;$i++) $r=put($call,'u1',"v$i",['name'=>'save','label'=>"L$i"]);
verify($r['backup']['version']===5 && $r['kept']===3,'five puts keep three versions');
$list=$call('list','u1',['name'=>'save'])['backups'];
verify(array_column($list,'version')===[5,4,3] && array_column($list,'label')===['L5','L4','L3'],'newest first '.json_encode(array_column($list,'version')));
verify($blobs()===3,'old blobs are erased');
verify(base64_decode($call('get','u1',['name'=>'save','version'=>4])['backup']['payload'])==='v4' && base64_decode($call('get','u1',['name'=>'save'])['backup']['payload'])==='v5','get a version, get the latest');
verify(base64_decode($call('get','u1',['name'=>'save','version'=>'3'])['backup']['payload'])==='v3','version as text (GET query)');
verify(refused(fn()=>$call('get','u1',['name'=>'save','version'=>2]),'backup_not_found',404),'rotated out');
foreach ([0,-1,'x',1.5,[]] as $bv) verify(refused(fn()=>$call('get','u1',['name'=>'save','version'=>$bv]),'invalid_backup'),'version '.json_encode($bv));
$setting(['versions'=>1]);
put($call,'u1','v6',['name'=>'save']);
verify(array_column($call('list','u1',['name'=>'save'])['backups'],'version')===[6] && $blobs()===1,'versions=1 keeps one and drops the two older ones');
$setting(['versions'=>10]);
for ($i=7;$i<=20;$i++) put($call,'u1',"v$i",['name'=>'save']);
verify(count($call('list','u1',['name'=>'save'])['backups'])===10 && $blobs()===10,'versions=10');
verify(refused(fn()=>$setting(['versions'=>11]),'invalid_limit') && refused(fn()=>$setting(['versions'=>0]),'invalid_limit'),'settings: versions 1 to 10');
$setting(['versions'=>3]);
put($call,'u1','v21',['name'=>'save']);
verify(array_column($call('list','u1',['name'=>'save'])['backups'],'version')===[21,20,19] && $blobs()===3,'lowering the setting trims on the next put');
$call('delete','u1',['name'=>'save']);
verify(put($call,'u1','fresh',['name'=>'save'])['backup']['version']===1,'after deleting every version numbering starts again');
echo "ok versions\n";

// ---- optimistic concurrency ----------------------------------------------------------------------------------------
put($call,'c1','a',['name'=>'cc']);
verify(put($call,'c1','b',['name'=>'cc','expected_version'=>1])['backup']['version']===2,'expected_version matches');
try { put($call,'c1','c',['name'=>'cc','expected_version'=>1]); verify(false,'no conflict raised'); } catch (Fault $e) { verify($e->getMessage()==='version_conflict' && $e->getCode()===409 && $e->details===['current_version'=>2],'conflict reports the current version'); }
verify(base64_decode($call('get','c1',['name'=>'cc'])['backup']['payload'])==='b','a refused put changes nothing');
verify(put($call,'c1','d',['name'=>'cc','expected_version'=>2.0===2.0?2:2])['backup']['version']===3,'second writer with the right version');
verify(put($call,'c2','new',['name'=>'cc','expected_version'=>0])['backup']['version']===1,'expected_version 0 = must not exist');
verify(refused(fn()=>put($call,'c2','again',['name'=>'cc','expected_version'=>0]),'version_conflict',409),'expected 0 on an existing name');
verify(refused(fn()=>put($call,'c3','x',['name'=>'cc','expected_version'=>1]),'version_conflict',409),'expected 1 on a missing name');
verify(put($call,'c2','null ok',['name'=>'cc','expected_version'=>null])['backup']['version']===2,'null means no check');
foreach (['abc',-1,1.5,[],true] as $ev) verify(refused(fn()=>put($call,'c2','x',['name'=>'cc','expected_version'=>$ev]),'invalid_backup'),'expected_version '.json_encode($ev));
echo "ok concurrency\n";

// ---- quotas at the exact boundary --------------------------------------------------------------------------------
$control->query('DELETE FROM app_backups');$store()->query("DELETE FROM files WHERE subject LIKE 'bk:%'");
$setting(['max_bytes'=>1024,'versions'=>10,'user_quota'=>3072,'app_quota'=>5120]);
foreach (['a','b','c'] as $n) put($call,'q1',blob(1024),['name'=>$n]);
verify($call('list','q1',[])['limits']['used']===3072,'user at exactly the quota');
verify(refused(fn()=>put($call,'q1',blob(1),['name'=>'d']),'backup_user_quota',409),'one byte over the user quota');
verify(refused(fn()=>put($call,'q1',blob(1024),['name'=>'a']),'backup_user_quota',409),'a second version does not fit while versions allow it');
$setting(['max_bytes'=>1024,'versions'=>1,'user_quota'=>3072,'app_quota'=>5120]);
verify(put($call,'q1',blob(1024,'z'),['name'=>'a'])['kept']===1 && $call('list','q1',[])['limits']['used']===3072,'rotation frees the old version first: replacing at exactly the quota works');
verify(put($call,'q2',blob(1024),['name'=>'a'])['kept']===1 && put($call,'q2',blob(1024),['name'=>'b'])['kept']===1,'second account');
$control->query('DELETE FROM app_backups');$store()->query("DELETE FROM files WHERE subject LIKE 'bk:%'");
$setting(['max_bytes'=>1024,'versions'=>1,'user_quota'=>3072,'app_quota'=>5120]);
foreach (['a','b','c'] as $n) put($call,'q1',blob(1024),['name'=>$n]);
put($call,'q2',blob(1024),['name'=>'a']);
put($call,'q2',blob(1024),['name'=>'b']);
verify($used()===5120,'app at exactly its quota');
verify(refused(fn()=>put($call,'q3',blob(1),['name'=>'a']),'backup_app_quota',409),'one byte over the app quota');
verify(put($call,'q2',blob(1024,'y'),['name'=>'a'])['kept']===1,'replacing at the app quota works (the old version is freed)');
verify(refused(fn()=>$setting(['max_bytes'=>2048,'user_quota'=>1024]),'invalid_backup_settings') && refused(fn()=>$setting(['max_bytes'=>1024,'user_quota'=>3072,'app_quota'=>3071]),'invalid_backup_settings'),'settings: quotas must fit each other');
verify($used()===5120 && $blobs()===5,'refusals changed nothing');
// the local pool of the app is a second ceiling
$setting(['max_bytes'=>1024,'versions'=>1,'user_quota'=>3072,'app_quota'=>1073741824]);
$projects->handle('application',base($projects)+['app'=>'demo','edit'=>true,'local_mb'=>0]+$app);
$before=[$used(),$blobs()];
verify(refused(fn()=>put($call,'q9',blob(10),['name'=>'a']),'quota',409) && [$used(),$blobs()]===$before,'local pool full: nothing is left behind');
$projects->handle('application',base($projects)+['app'=>'demo','edit'=>true,'local_mb'=>20]+$app);
// names
$control->query('DELETE FROM app_backups');$store()->query("DELETE FROM files WHERE subject LIKE 'bk:%'");
$setting(['max_bytes'=>1024,'versions'=>3,'user_quota'=>1000000,'app_quota'=>5000000]);
for ($i=1;$i<=AppBackup::MAX_NAMES;$i++) put($call,'n1','x',['name'=>"n$i"]);
verify(refused(fn()=>put($call,'n1','x',['name'=>'n21']),'backup_names',409) && put($call,'n1','y',['name'=>'n1'])['backup']['version']===2,'20 names per account');
echo "ok quotas\n";

// ---- delete ---------------------------------------------------------------------------------------------------------
$control->query('DELETE FROM app_backups');$store()->query("DELETE FROM files WHERE subject LIKE 'bk:%'");
for ($i=1;$i<=3;$i++) put($call,'d1',"v$i",['name'=>'s']);
put($call,'d2','other',['name'=>'s']);
verify($call('delete','d1',['name'=>'s','version'=>2])===['removed'=>1] && array_column($call('list','d1',[])['backups'],'version')===[3,1],'delete one version');
verify($call('delete','d1',['name'=>'s'])===['removed'=>2] && $call('list','d1',[])['backups']===[] && $blobs()===1,'delete every version of a name');
verify(refused(fn()=>$call('delete','d1',['name'=>'s']),'backup_not_found',404),'delete again');
verify(refused(fn()=>$call('delete','d1',['name'=>'../s']),'invalid_backup'),'hostile name');
verify(count($call('list','d2',[])['backups'])===1,'another account untouched');
$call('delete','d2',[ 'name'=>'s']);

// ---- disabled -------------------------------------------------------------------------------------------------------
put($call,'e1','keep me');
$setting(['enabled'=>false]);
verify(refused(fn()=>put($call,'e1','new'),'backup_disabled',403),'disabled: put refused');
verify(base64_decode($call('get','e1',[])['backup']['payload'])==='keep me' && $call('list','e1',[])['limits']['enabled']===false,'disabled: the person can still list, read and delete');
verify($call('delete','e1',[])===['removed'=>1],'disabled: delete works');
$setting(['enabled'=>true]);

// ---- a failed put leaves the previous version intact -----------------------------------------------------------------
put($call,'f1','good',['name'=>'f']);
$failing=new class($control) implements Db {
    public bool $fail=true;
    public function __construct(private Db $inner) {}
    public function query(string $sql,array $values=[]): \PDOStatement { if ($this->fail && str_starts_with($sql,'INSERT INTO app_backups')) throw new \RuntimeException('disk full'); return $this->inner->query($sql,$values); }
    public function rows(string $sql,array $values=[]): array { return $this->inner->rows($sql,$values); }
    public function one(string $sql,array $values=[]): ?array { return $this->inner->one($sql,$values); }
    public function atomic(callable $work): mixed { return $this->inner->atomic($work); }
    public function has(string $kind,string $name): bool { return $this->inner->has($kind,$name); }
    public function hasColumn(string $table,string $column): bool { return $this->inner->hasColumn($table,$column); }
    public function check(): string { return $this->inner->check(); }
};
$before=[$used(),$blobs(),$control->one('SELECT count(*) n FROM app_backups')['n']];
$threw=false;
try { put($call,'f1','half written',['name'=>'f'],'demo',$failing); } catch (\RuntimeException) { $threw=true; }
verify($threw,'the injected failure surfaced');
verify([$used(),$blobs(),$control->one('SELECT count(*) n FROM app_backups')['n']]===$before && base64_decode($call('get','f1',['name'=>'f'])['backup']['payload'])==='good','failure after the blob was stored: the blob is removed and the old version is intact');
// a blob without metadata (a crash between the two steps) is never listed and is erased by reconcile()
$store()->query("INSERT INTO files VALUES('deadbeefdeadbeefdeadbeefdeadbeef','bk:f1','f','_backups','application/octet-stream',3,0,CAST('abc' AS BLOB),?)",[time()]);
verify(count($call('list','f1',[])['backups'])===1,'orphan not listed');
AppBackup::reconcile($control,$store(),$pid,['demo']);
verify($store()->one("SELECT 1 x FROM files WHERE id='deadbeefdeadbeefdeadbeefdeadbeef'")===null && count($call('list','f1',[])['backups'])===1,'reconcile erases the orphan and keeps real backups');
// bytes erased by the owner (file-delete) leave an entry that answers 404 and is cleaned by reconcile()
$id=$control->one('SELECT id FROM app_backups WHERE subject=?',['f1'])['id'];
$store()->query('DELETE FROM files WHERE id=?',[$id]);
verify(refused(fn()=>$call('get','f1',['name'=>'f']),'backup_not_found',404),'entry without bytes: not found');
AppBackup::reconcile($control,$store(),$pid,['demo']);
verify($call('list','f1',[])['backups']===[],'reconcile drops the entry without bytes');
// corrupted bytes are never returned
put($call,'f2','sound',['name'=>'f']);
$id=$control->one('SELECT id FROM app_backups WHERE subject=?',['f2'])['id'];
$store()->query("UPDATE files SET body=CAST('tampered' AS BLOB) WHERE id=?",[$id]);
verify(refused(fn()=>$call('get','f2',['name'=>'f']),'backup_corrupt',500),'stored bytes that no longer match the checksum are refused');
$call('delete','f2',['name'=>'f']);
echo "ok failures\n";

// ---- owner: settings and stats ---------------------------------------------------------------------------------------
$control->query('DELETE FROM app_backups');$store()->query("DELETE FROM files WHERE subject LIKE 'bk:%'");
$s=$admin('backup-stats',['app'=>'demo']);
verify($s['settings']===AppBackup::defaults() && $s['stats']['backups']===0 && $s['top']===[] && $s['stats']['newest']===null,'defaults before any setting');
verify($s['defaults']['max_bytes']===1048576 && $s['defaults']['versions']===3 && $s['limits']['hard_cap']===5242880,'default 1 MiB, 3 versions, hard cap 5 MiB');
$setting(['max_bytes'=>5000,'versions'=>2,'user_quota'=>10000,'app_quota'=>30000]);
verify($admin('backup-stats',['app'=>'demo'])['settings']===['enabled'=>true,'max_bytes'=>5000,'versions'=>2,'user_quota'=>10000,'app_quota'=>30000],'settings saved');
put($call,'s1',blob(3000),['name'=>'a']);put($call,'s1',blob(1000),['name'=>'b']);put($call,'s2',blob(500),['name'=>'a']);
$s=$admin('backup-stats',['app'=>'demo']);
verify($s['stats']['backups']===3 && $s['stats']['users']===2 && $s['stats']['bytes']===4500,'stats totals');
verify($s['top'][0]['user']==='s1' && $s['top'][0]['bytes']===4000 && $s['top'][0]['names']===2 && $s['top'][1]['user']==='s2','top users by size');
verify(!str_contains(json_encode($s),'payload') && !str_contains(json_encode($s),'checksum'),'stats never expose content');
verify(refused(fn()=>$admin('backup-settings',['app'=>'demo','version'=>v($projects)-1,'enabled'=>true,'max_bytes'=>5000,'versions'=>2,'user_quota'=>10000,'app_quota'=>30000]),'stale',409),'settings need the current version');
$v0=v($projects);$setting();
verify(v($projects)===$v0+1,'settings bump the version');
verify(refused(fn()=>$admin('backup-settings',['app'=>'nope','version'=>v($projects),'enabled'=>true]),'unknown_app',404),'unknown app');
verify(refused(fn()=>$setting(['enabled'=>'yes']),'invalid_input') && refused(fn()=>$admin('backup-settings',['app'=>'demo','version'=>v($projects),'enabled'=>true,'max_bytes'=>5000,'versions'=>2,'user_quota'=>10000,'app_quota'=>30000,'x'=>1]),'invalid_input'),'types and unknown fields');
verify(refused(fn()=>$admin('backup-purge-user',['app'=>'demo','user'=>'../x']),'invalid_input'),'hostile user id');
$setting(['max_bytes'=>5000,'versions'=>2,'user_quota'=>10000,'app_quota'=>30000]);
verify($admin('backup-purge-user',['app'=>'demo','user'=>'s1'])===['removed'=>2] && $call('list','s1',[])['backups']===[] && count($call('list','s2',[])['backups'])===1 && $blobs()===1,'purge one account only, bytes included');
verify($admin('backup-purge-user',['app'=>'demo','user'=>'s1'])===['removed'=>0],'purge is repeatable');
$audit=json_encode($control->rows('SELECT action FROM audit WHERE pid=?',[$pid]));
verify(str_contains($audit,'backup-settings') && str_contains($audit,'backup-purge-user') && !str_contains($audit,'s1'),'audit rows without account ids');
// through Projects::handle
$viaProjects=$projects->handle('backup-stats',['project'=>'my-app','env'=>'prod','app'=>'demo']);
verify($viaProjects['stats']['backups']===1,'owner action routed by Projects::handle');
echo "ok owner\n";

// ---- account deletion -------------------------------------------------------------------------------------------------
$auth=$projects->storeFor($projects->find('my-app','prod'),$projects->platform()->app($pid,'shared1'),'auth');
$me=Identity::handle($auth,'register',['email'=>'gone@example.com','password'=>'a-long-enough-pass'],'');
$other=Identity::handle($auth,'register',['email'=>'stay@example.com','password'=>'a-long-enough-pass'],'');
$setting();
put($call,$me['id'],'mine 1',['name'=>'a'],'shared1');put($call,$me['id'],'mine 2',['name'=>'b'],'shared2');put($call,$other['id'],'theirs',['name'=>'a'],'shared1');
put($call,$me['id'],'own store',['name'=>'a'],'demo');   // the same id in an app with its own accounts (never happens in practice; must not break)
verify($blobs('shared1')===3,'three blobs in the shared store');
$sh1=$projects->platform()->app($pid,'shared1');
Identity::delete($auth,$store('shared1'),$me['access'],['password'=>'a-long-enough-pass'],fn($id)=>$projects->purgeAccount($projects->find('my-app','prod'),$sh1,$id,fn($x)=>null));
verify($call('list',$me['id'],[],null,'shared1')['backups']===[] && $call('list',$me['id'],[],null,'shared2')['backups']===[],'account deletion removes the backups of every app that shares the account');
verify($blobs('shared1')===1 && count($call('list',$other['id'],[],null,'shared1')['backups'])===1,'only the deleted account is affected; the other account keeps its backup');
verify($store('shared1')->one('SELECT count(*) n FROM files WHERE subject LIKE ?',['bk:'.$me['id']])['n']===0,'no blob left');
echo "ok account deletion\n";

// ---- restore must not bring a deleted backup back ----------------------------------------------------------------------
$projects->handle('settings',base($projects)+['name'=>'My App','enabled'=>true,'quota'=>20,'services'=>['config','auth','database','storage']]);
$control->query('DELETE FROM app_backups WHERE app=?',['demo']);$store()->query("DELETE FROM files WHERE subject LIKE 'bk:%'");
put($call,'r1','will be deleted',['name'=>'old']);
put($call,'r1','stays',['name'=>'keep']);
$snap=$projects->handle('backup',base($projects)+['target'=>'demo']);
$call('delete','r1',['name'=>'old']);
put($call,'r1','made after',['name'=>'late']);
verify($blobs()===2 && count($call('list','r1',[])['backups'])===2,'before restore: keep + late');
$projects->handle('settings',base($projects)+['name'=>'My App','enabled'=>false,'quota'=>20,'services'=>['config','auth','database','storage']]);
$projects->handle('restore',base($projects)+['digest'=>$snap['digest'],'target'=>'demo']);
$names=array_column($call('list','r1',[])['backups'],'name');
verify($names===['keep'],'restore: the deleted backup stays deleted, the one the snapshot lacks is dropped: '.json_encode($names));
verify($blobs()===1 && $store()->one("SELECT count(*) n FROM files WHERE subject='bk:r1'")['n']===1,'restore: exactly the listed blob remains');
verify(base64_decode($call('get','r1',['name'=>'keep'])['backup']['payload'])==='stays','restore: the kept backup still reads back');
$projects->handle('settings',base($projects)+['name'=>'My App','enabled'=>true,'quota'=>20,'services'=>['config','auth','database','storage']]);
echo "ok restore\n";

// ---- paused and trashed -----------------------------------------------------------------------------------------------
$projects->handle('settings',base($projects)+['name'=>'My App','enabled'=>false,'quota'=>20,'services'=>['config','auth','database','storage']]);
verify(refused(fn()=>$projects->authorize($projects->find('my-app','prod'),$publicKey,'backup','backup.use',$projects->platform()->app($pid,'demo')),'disabled',403),'paused environment');
$projects->handle('settings',base($projects)+['name'=>'My App','enabled'=>true,'quota'=>20,'services'=>['config','auth','database','storage']]);
verify(refused(fn()=>$projects->handle('backup-stats',['project'=>'my-app','env'=>'prod','app'=>'nope']),'unknown_app',404),'unknown app');
$projects->handle('trash',['project'=>'my-app','env'=>'prod','confirm'=>'my-app/prod','version'=>v($projects)]);
verify(refused(fn()=>$projects->find('my-app','prod'),'project_trashed',410) && refused(fn()=>$projects->handle('backup-stats',['project'=>'my-app','env'=>'prod','app'=>'demo']),'project_trashed',410),'trashed environment answers 410');
echo "app-backup: all checks passed\n";
