<?php
declare(strict_types=1);
// Trash for environments: soft delete, restore, permanent purge (console rows, SQLite files, R2 queue), auto purge, edge cases.
// Runs on SQLite, or on MariaDB when database.default.* is set. No network: R2 is a fake behind ProviderHttp.
use App\Cloud\{Control,Store,Fault,Projects,Push,Licensing,Idempotency,Objects,Connectors,ProviderHttp,Trash};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function refused(callable $f,string $code,?int $status=null):bool {
    try { $f(); return false; } catch (Fault $e) { return $e->getMessage()===$code && ($status===null || $e->getCode()===$status); }
}
$secret=str_repeat('k',64);
$root=sys_get_temp_dir().'/trash'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$control=Control::init($root.'control');
$http=new class extends ProviderHttp {
    public array $objects=[];
    public bool $fail=false;
    public int $deletes=0;
    public function send(string $url,string $method,string $body,array $headers=[],?string $aws=null):string {
        if ($method==='PUT') $this->objects[$url]=$body;
        if ($method==='DELETE') { if ($this->fail) throw new Fault('provider_unavailable',502); $this->deletes++; unset($this->objects[$url]); }
        return $this->objects[$url]??'';
    }
};
$projects=new Projects($control,$root,$secret,$http);
$trash=$projects->trash();
$projects->platform()->install();
verify($trash->ready(),'trash columns exist (SQLite lazy ALTER or imported schema)');

$app=['edit'=>false,'name'=>'Web','platform'=>'web','client'=>'web','origin'=>'https://my-app.example.com','enabled'=>true,'scopes'=>['config.read','auth.start','documents.read','documents.write','files.read','files.write','objects.read','objects.write','push.register','licenses.use'],
    'daily'=>1000,'storage_mb'=>5,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false];
function setup(Projects $projects,string $project,string $env,array $app): array {
    $projects->handle('create',['project'=>$project,'env'=>$env,'name'=>'My App']);
    $p=$projects->find($project,$env);
    $projects->handle('settings',['project'=>$project,'env'=>$env,'version'=>$p['version'],'name'=>'My App','enabled'=>true,'quota'=>5,'services'=>['config','auth','database','storage','licenses']]);
    $p=$projects->find($project,$env);
    $key=$projects->handle('application',['project'=>$project,'env'=>$env,'version'=>$p['version'],'app'=>'web']+$app)['secret'];
    return [$projects->find($project,$env),$key];
}
[$prod,$key]=setup($projects,'my-app','prod',$app);
[$dev,$devKey]=setup($projects,'my-app','dev',$app);
$webApp=$projects->platform()->app($prod['id'],'web');
verify($projects->authorize($prod,$key,'config','config.read',$webApp)==='public','key works before trash');

// Seed rows in every kind of table so the purge has something to remove.
$pid=$prod['id'];
$control->query("INSERT INTO usage_daily(pid,app,day,metric,count) VALUES(?,?,?,?,?)",[$pid,'web','2026-01-01','requests',3]);
$control->query("INSERT INTO notices(pid,app,title,body,created,expires,active) VALUES(?,?,?,?,?,?,1)",[$pid,'web','t','b',time(),time()+99]);
Push::install($control);
$control->query("INSERT INTO push_topics(pid,app,topic,installation,created) VALUES(?,?,?,?,?)",[$pid,'web','news',str_repeat('a',64),time()]);
Licensing::install($control);
$control->query("INSERT INTO licenses(id,pid,label,mode,subject,features,seats,hardware,pin,created) VALUES('lic1',?,'L','account','u1','[]',0,'off',NULL,?)",[$pid,time()]);
$control->query("INSERT INTO license_events(license,action,created) VALUES('lic1','issued',?)",[time()]);
$control->query("INSERT INTO email_suppression(pid,recipient,reason,created) VALUES(?,?,?,?)",[$pid,'a@example.invalid','bounce',time()]);
Idempotency::run($control,$pid.'/web/x','idem-key-0001','route',['a'=>1],fn()=>['ok'=>1]);
Idempotency::run($control,'owner/'.hash('sha256',json_encode(['my-app','prod'])).'/trash','idem-key-0002','route',['a'=>1],fn()=>['ok'=>1]);
Idempotency::run($control,$dev['id'].'/web/x','idem-key-0003','route',['a'=>1],fn()=>['ok'=>1]);
$projects->handle('connector',['project'=>'my-app','env'=>'prod','version'=>$projects->find('my-app','prod')['version'],'service'=>'r2','enabled'=>true,'account'=>str_repeat('a',32),'bucket'=>'bucket','access'=>'staging_only','secret'=>bin2hex(random_bytes(20))]);
$r2=new Objects($control,new Connectors($control,$secret),$http);
$r2ids=[$r2->put($webApp,'person','a.txt','aaa')['id'],$r2->put($webApp,'person','b.txt','bbb')['id'],$r2->put($webApp,'person','c.txt','ccc')['id']];
verify(count($http->objects)===3,'three R2 objects');
file_put_contents($root.$pid.'.backup','x');file_put_contents($root.$pid.'.2.backup','x');file_put_contents($root.$pid.'.3.backup','x');
file_put_contents($root.$pid.'.prerestore.backup','x');file_put_contents($root.$pid.'_web.sqlite','x');
file_put_contents($root.'untouched.sqlite','keep');
$files=fn(string $id)=>array_values(array_filter(scandir($root),fn($n)=>str_starts_with($n,$id.'.') || str_starts_with($n,$id.'_')));

$prod=$projects->find('my-app','prod');
// ---- trash: guards ----------------------------------------------------------------------------------------------------
verify(refused(fn()=>$projects->handle('trash',['project'=>'my-app','env'=>'prod','confirm'=>'my-app/prod','version'=>$prod['version']+5]),'stale',409),'stale version');
verify(refused(fn()=>$projects->handle('trash',['project'=>'my-app','env'=>'prod','confirm'=>'my-app','version'=>$prod['version']]),'wrong_confirmation'),'wrong confirmation');
verify(refused(fn()=>$projects->handle('trash',['project'=>'my-app','env'=>'prod','version'=>$prod['version']]),'wrong_confirmation'),'missing confirmation');
verify(refused(fn()=>$projects->handle('trash',['project'=>'nope-app','env'=>'prod','confirm'=>'nope-app/prod','version'=>1]),'unknown_project',404),'unknown');
verify($projects->find('my-app','prod')['id']===$pid,'nothing changed after refusals');

// ---- trash an environment -----------------------------------------------------------------------------------------------
$done=$projects->handle('trash',['project'=>'my-app','env'=>'prod','confirm'=>'my-app/prod','version'=>$prod['version']]);
verify($done['trashed']===['my-app/prod'] && $done['purge_after']>time()+29*86400,'purge_after is 30 days out');
verify(refused(fn()=>$projects->find('my-app','prod'),'project_trashed',410),'find refuses a trashed environment with 410');
verify(refused(fn()=>$projects->handle('view',['project'=>'my-app','env'=>'prod']),'project_trashed',410),'owner view refused');
verify(refused(fn()=>$projects->handle('settings',['project'=>'my-app','env'=>'prod','version'=>1]),'project_trashed',410),'owner write refused');
verify(refused(fn()=>$projects->handle('push-devices',['project'=>'my-app','env'=>'prod']),'project_trashed',410),'push admin refused');
verify(refused(fn()=>$projects->handle('trash',['project'=>'my-app','env'=>'prod','confirm'=>'my-app/prod','version'=>1]),'already_trashed',409),'trash twice');
verify($projects->find('my-app','dev')['id']===$dev['id'] && $projects->authorize($projects->find('my-app','dev'),$devKey,'config','config.read',$projects->platform()->app($dev['id'],'web'))==='public','sibling environment keeps working');
$view=$projects->handle('view',['project'=>'my-app','env'=>'dev','section'=>'overview']);
verify(array_column($view['projects'],'env')===['dev'],'scope picker hides the trashed environment');
$view=$projects->handle('view',['section'=>'overview']);
verify($view['selected']['env']==='dev','default selection skips trashed environments');
verify(refused(fn()=>$projects->handle('create',['project'=>'my-app','env'=>'prod','name'=>'X']),'trashed',409),'name stays reserved while trashed');
verify(refused(fn()=>$projects->handle('create',['project'=>'my-app','env'=>'dev','name'=>'X']),'duplicate',409),'live duplicate still duplicate');
verify($control->one('SELECT count(*) n FROM projects')['n']===2 && $files($pid)!==[],'nothing deleted yet');
$list=$projects->handle('trash-list',[]);
verify(!$list['schema_outdated'] && count($list['items'])===1 && $list['items'][0]['env']==='prod' && $list['items'][0]['days_left']===30 && $list['items'][0]['remote_files']===3,'trash list');
verify($control->one('SELECT count(*) n FROM keys WHERE pid=? AND revoked IS NULL',[$pid])['n']===1,'keys are kept (not revoked), just unreachable');

// ---- restore -------------------------------------------------------------------------------------------------------------
verify(refused(fn()=>$projects->handle('trash-restore',['project'=>'my-app','env'=>'dev']),'not_trashed',409),'restore a live one');
// 29 days later it can still be restored.
$control->query('UPDATE projects SET trashed_at=?,purge_after=? WHERE id=?',[time()-29*86400,time()+86400,$pid]);
verify($projects->handle('trash-restore',['project'=>'my-app','env'=>'prod'])['restored']==='my-app/prod','restore after 29 days');
$prod=$projects->find('my-app','prod');
verify($prod['enabled']===1 && $prod['trashed_at']===null && $projects->authorize($prod,$key,'config','config.read',$webApp)==='public','restored: enabled as before and the same key works');
verify(count($projects->handle('trash-list',[])['items'])===0,'list empty after restore');

// a paused environment comes back paused
$projects->handle('settings',['project'=>'my-app','env'=>'prod','version'=>$prod['version'],'name'=>'My App','enabled'=>false,'quota'=>5,'services'=>['config','auth','database','storage','licenses']]);
$prod=$projects->find('my-app','prod');
$projects->handle('trash',['project'=>'my-app','env'=>'prod','confirm'=>'my-app/prod','version'=>$prod['version']]);
$projects->handle('trash-restore',['project'=>'my-app','env'=>'prod']);
verify($projects->find('my-app','prod')['enabled']===0,'a paused environment is restored paused');
$prod=$projects->find('my-app','prod');
$projects->handle('settings',['project'=>'my-app','env'=>'prod','version'=>$prod['version'],'name'=>'My App','enabled'=>true,'quota'=>5,'services'=>['config','auth','database','storage','licenses']]);

// ---- purge guards ----------------------------------------------------------------------------------------------------------
verify(refused(fn()=>$projects->handle('trash-purge',['project'=>'my-app','env'=>'prod','confirm'=>'my-app/prod']),'not_trashed',409),'a live environment cannot be purged');
$prod=$projects->find('my-app','prod');
$projects->handle('trash',['project'=>'my-app','env'=>'prod','confirm'=>'my-app/prod','version'=>$prod['version']]);
verify(refused(fn()=>$projects->handle('trash-purge',['project'=>'my-app','env'=>'prod','confirm'=>'my-app/prod']),'too_soon',409),'purge inside the first minute is refused');
$control->query('UPDATE projects SET trashed_at=? WHERE id=?',[time()-120,$pid]);
verify(refused(fn()=>$projects->handle('trash-purge',['project'=>'my-app','env'=>'prod','confirm'=>'prod']),'wrong_confirmation'),'purge needs the typed name');
verify($files($pid)!==[] && $control->one('SELECT count(*) n FROM projects WHERE id=?',[$pid])['n']===1,'refusals deleted nothing');

// R2 down: the purge reports what is left and deletes nothing else
$http->fail=true;
$r=$projects->handle('trash-purge',['project'=>'my-app','env'=>'prod','confirm'=>'my-app/prod']);
verify($r['purged']===false && $r['remote_remaining']===3,'R2 failing: not finished, 3 objects remain');
verify(count($http->objects)===3 && $control->one('SELECT count(*) n FROM projects WHERE id=?',[$pid])['n']===1 && $files($pid)!==[],'nothing erased while R2 objects remain');
verify($control->one('SELECT count(*) n FROM remote_cleanup')['n']===3,'objects sit in the retry queue');
verify(refused(fn()=>$projects->handle('trash-restore',['project'=>'my-app','env'=>'prod']),'purging',409),'cannot restore after a purge started');
// An archived app inside the environment leaves a lifecycle row; permanent delete must remove it too.
\App\Cloud\AppLifecycle::install($control);
$control->query('INSERT INTO app_lifecycle(pid,slug,state,changed,purge_after,revoked_keys,was_enabled) VALUES(?,?,?,?,NULL,?,?)',[$pid,'ghost','archived',time(),'[]',1]);
// R2 back: resume
$http->fail=false;
$r=$projects->handle('trash-purge',['project'=>'my-app','env'=>'prod','confirm'=>'my-app/prod']);
verify($r['purged']===true && $r['remote_remaining']===0 && !$http->objects,'purge resumed and deleted the R2 objects');
verify($control->one('SELECT count(*) n FROM projects WHERE id=?',[$pid])['n']===0,'project row gone');
verify($files($pid)===[] && is_file($root.'untouched.sqlite'),'environment files gone, others untouched');
// Nothing keyed by this pid is left in any table; the sibling and the idempotency rows survive.
$tables=$control instanceof Store
    ? array_column($control->rows("SELECT m.name FROM sqlite_master m WHERE m.type='table' AND EXISTS (SELECT 1 FROM pragma_table_info(m.name) WHERE name='pid')"),'name')
    : array_column($control->rows("SELECT table_name name FROM information_schema.columns WHERE table_schema=DATABASE() AND column_name='pid'"),'name');
verify(count($tables)>=20,'checked '.count($tables).' tables with a pid column');
foreach ($tables as $t) verify($control->one('SELECT count(*) n FROM `'.$t.'` WHERE pid=?',[$pid])['n']===0,"no rows left in $t");
verify($control->one('SELECT count(*) n FROM licenses WHERE id=?',['lic1'])['n']===0 && $control->one('SELECT count(*) n FROM license_events WHERE license=?',['lic1'])['n']===0,'licenses and events gone');
verify($control->one("SELECT count(*) n FROM idempotency WHERE scope LIKE ?",[$pid.'/%'])['n']===0 && $control->one("SELECT count(*) n FROM idempotency WHERE scope LIKE 'owner/%'")['n']===0,'idempotency rows gone');
verify($control->one("SELECT count(*) n FROM idempotency WHERE scope LIKE ?",[$dev['id'].'/%'])['n']===1,'other environment idempotency kept');
verify($control->one('SELECT count(*) n FROM keys WHERE pid=?',[$dev['id']])['n']===1 && $control->one('SELECT count(*) n FROM apps WHERE pid=?',[$dev['id']])['n']===1,'sibling console rows untouched');
verify($control->one("SELECT count(*) n FROM audit WHERE pid IS NULL AND action LIKE 'trash-purge:my-app/prod%'")['n']===1,'owner-level audit row written');
// twice
$r=$projects->handle('trash-purge',['project'=>'my-app','env'=>'prod','confirm'=>'my-app/prod']);
verify($r['purged']===true && ($r['already'] ?? false)===true,'purge twice is harmless');
verify(refused(fn()=>$projects->find('my-app','prod'),'unknown_project',404),'gone for good');
// the name can be used again
$projects->handle('create',['project'=>'my-app','env'=>'prod','name'=>'Fresh']);
verify($projects->find('my-app','prod')['id']!==$pid,'name reuse after purge gets a new id');
verify(refused(fn()=>$projects->handle('trash-purge',['project'=>'my-app','env'=>'prod','confirm'=>'my-app/prod']),'not_trashed',409),'a purge replayed after name reuse never touches the new live environment');

// ---- abandon the remote objects (explicit) -----------------------------------------------------------------------------------
[$x,$xkey]=setup($projects,'other-app','prod',$app);
$projects->handle('connector',['project'=>'other-app','env'=>'prod','version'=>$projects->find('other-app','prod')['version'],'service'=>'r2','enabled'=>true,'account'=>str_repeat('a',32),'bucket'=>'bucket','access'=>'staging_only','secret'=>bin2hex(random_bytes(20))]);
$xapp=$projects->platform()->app($x['id'],'web');
$r2->put($xapp,'person','a.txt','aaa');
$projects->handle('trash',['project'=>'other-app','env'=>'prod','confirm'=>'other-app/prod','version'=>$projects->find('other-app','prod')['version']]);
$control->query('UPDATE projects SET trashed_at=? WHERE id=?',[time()-120,$x['id']]);
$http->fail=true;
verify($projects->handle('trash-purge',['project'=>'other-app','env'=>'prod','confirm'=>'other-app/prod'])['purged']===false,'stuck on R2');
$r=$projects->handle('trash-purge',['project'=>'other-app','env'=>'prod','confirm'=>'other-app/prod','abandon_remote'=>true]);
verify($r['purged']===true && $control->one('SELECT count(*) n FROM remote_files WHERE pid=?',[$x['id']])['n']===0 && $control->one("SELECT count(*) n FROM audit WHERE action LIKE 'trash-purge-abandoned:other-app/prod'")['n']===1,'abandon is explicit and audited');
$http->fail=false;

// ---- whole project, last project, only environment, limit counting -----------------------------------------------------------
[$only,$onlyKey]=setup($projects,'solo-app','prod',$app);
verify(refused(fn()=>$projects->handle('trash',['project'=>'solo-app','confirm'=>'solo-app/prod']),'wrong_confirmation'),'project trash needs the project name');
$r=$projects->handle('trash',['project'=>'solo-app','confirm'=>'solo-app']);
verify($r['trashed']===['solo-app/prod'],'only environment trashed with the project');
verify(refused(fn()=>$projects->handle('trash',['project'=>'solo-app','confirm'=>'solo-app']),'already_trashed',409),'nothing left to trash');
// 12 environments cap counts trashed ones
$n=(int)$control->one('SELECT count(*) n FROM projects')['n'];
for ($i=0;$n+$i<12;$i++) $projects->handle('create',['project'=>'fill'.chr(97+$i),'env'=>'prod','name'=>'X']);
verify(refused(fn()=>$projects->handle('create',['project'=>'one-more','env'=>'prod','name'=>'X']),'project_limit'),'cap reached');
$projects->handle('trash-restore',['project'=>'solo-app','env'=>'prod']);
$projects->handle('trash',['project'=>'solo-app','confirm'=>'solo-app']);
verify(refused(fn()=>$projects->handle('create',['project'=>'one-more','env'=>'prod','name'=>'X']),'project_limit'),'a trashed environment still counts toward the cap');
$control->query('UPDATE projects SET trashed_at=? WHERE id=?',[time()-120,$only['id']]);
$projects->handle('trash-purge',['project'=>'solo-app','env'=>'prod','confirm'=>'solo-app/prod']);
$projects->handle('create',['project'=>'one-more','env'=>'prod','name'=>'X']);
// ---- project-level trash takes every live environment; the last project can be trashed -------------------------------------
$projects->handle('trash',['project'=>'my-app','confirm'=>'my-app']);
verify(refused(fn()=>$projects->find('my-app','dev'),'project_trashed',410) && refused(fn()=>$projects->find('my-app','prod'),'project_trashed',410),'both environments trashed');
$left=array_column($projects->handle('view',['project'=>'one-more','env'=>'prod'])['projects'],'project');
verify(!in_array('my-app',$left,true),'trashed project not in the scope picker');

// ---- automatic purge on a later owner request --------------------------------------------------------------------------------
verify($trash->due()===0,'nothing due yet');
$control->query('UPDATE projects SET purge_after=? WHERE project=?',[time()-5,'my-app']);
verify($trash->due()===2,'two due');
$control->query('UPDATE projects SET purge_after=? WHERE project=?',[time()+9999,'fill'.'a']);
$n=$trash->auto(1);
verify($n===1 && $control->one("SELECT count(*) n FROM projects WHERE project='my-app'")['n']===1,'auto purge is bounded per call');
$n=$trash->auto();
verify($n===1 && $control->one("SELECT count(*) n FROM projects WHERE project='my-app'")['n']===0,'second call finishes');
verify($control->one("SELECT count(*) n FROM audit WHERE pid IS NULL AND action LIKE 'trash-auto-purge:my-app/%'")['n']===2,'auto purge is audited');
verify($trash->auto()===0,'nothing more to do');

// ---- a failed R2 during auto purge never raises and never loses the item ---------------------------------------------------
[$y,$ykey]=setup($projects,'late-app','prod',$app);
$projects->handle('connector',['project'=>'late-app','env'=>'prod','version'=>$projects->find('late-app','prod')['version'],'service'=>'r2','enabled'=>true,'account'=>str_repeat('a',32),'bucket'=>'bucket','access'=>'staging_only','secret'=>bin2hex(random_bytes(20))]);
$r2->put($projects->platform()->app($y['id'],'web'),'person','a.txt','aaa');
$projects->handle('trash',['project'=>'late-app','env'=>'prod','confirm'=>'late-app/prod','version'=>$projects->find('late-app','prod')['version']]);
$control->query('UPDATE projects SET purge_after=? WHERE id=?',[time()-5,$y['id']]);
$http->fail=true;
$held=count($http->objects);
$trash->auto();
verify($control->one('SELECT count(*) n FROM projects WHERE id=?',[$y['id']])['n']===1 && count($http->objects)===$held,'kept while R2 fails');
$http->fail=false;
$trash->auto();
verify($control->one('SELECT count(*) n FROM projects WHERE id=?',[$y['id']])['n']===0 && count($http->objects)===$held-1,'finished once R2 answers');

// ---- schema_outdated (MySQL before the ALTER): simulate by hiding the column check ----------------------------------------------
$old=new class($control,$root,$secret) extends Trash { public function ready(): bool { return false; } };
verify(refused(fn()=>$old->trash(['project'=>'x-app','confirm'=>'x-app']),'schema_outdated',409),'trash refused with schema_outdated');
verify($old->items()['schema_outdated']===true && $old->due()===0 && $old->live()==='1=1','list flags it, nothing breaks');

// ---- lazy forward-only ALTER on an SQLite console database made before Trash existed --------------------------------------------
if ($control instanceof Store) {
    $legacy=new Store($root.'legacy.sqlite',true);
    $sql=str_replace(' trashed_at INTEGER, purge_after INTEGER, purge_started INTEGER,','',file_get_contents(__DIR__.'/../api.almhdy24.com/app/Cloud/control.sql'));
    verify($sql!==file_get_contents(__DIR__.'/../api.almhdy24.com/app/Cloud/control.sql'),'legacy schema built');
    foreach (array_filter(array_map('trim',explode(';',$sql))) as $statement) if (!str_starts_with($statement,'PRAGMA')) $legacy->query($statement);
    $legacy->query('PRAGMA user_version=1');
    $legacy->query("INSERT INTO projects(id,project,env,name) VALUES('old1','old-app','prod','Old')");
    verify(!$legacy->hasColumn('projects','trashed_at'),'legacy has no column');
    $old=new Projects($legacy,$root,$secret,$http);
    verify($old->find('old-app','prod')['id']==='old1','app routes work before the owner touches Trash');
    $old->handle('trash-list',[]);
    verify($legacy->hasColumn('projects','trashed_at') && $legacy->hasColumn('projects','purge_after') && $legacy->hasColumn('projects','purge_started'),'owner request added the columns');
    $old->handle('trash',['project'=>'old-app','env'=>'prod','confirm'=>'old-app/prod','version'=>1]);
    verify(refused(fn()=>$old->find('old-app','prod'),'project_trashed',410),'works on the migrated database');
    $again=new Projects($legacy,$root,$secret,$http);   // second process: columns already there, no second ALTER
    verify($again->trash()->ready(),'idempotent');
}
array_map('unlink',glob($root.'*'));rmdir($root);
echo "PASS trash: soft delete, 410, restore, purge (rows, files, R2 queue, abandon), auto purge, limits, reuse, schema_outdated\n";
