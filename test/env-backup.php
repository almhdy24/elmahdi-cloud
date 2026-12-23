<?php
declare(strict_types=1);
use App\Cloud\{BackupDownload,Control,Db,Store,Fault,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function refused(callable $f,string $code):bool { try { $f(); return false; } catch (Fault $e) { return $e->getMessage()===$code; } }
// A1: "Create backup" at environment scope must cover every private app store, not only the shared one.
$root=sys_get_temp_dir().'/envbk'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$control=Control::init($root.'control');
$projects=new Projects($control,$root,str_repeat('k',64));
$projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
$v=fn()=>$projects->find('shop','prod')['version'];
$base=['project'=>'shop','env'=>'prod'];
$projects->handle('settings',$base+['version'=>$v(),'name'=>'Shop','enabled'=>true,'quota'=>5,'services'=>['config','auth','database','storage']]);
$input=['edit'=>false,'name'=>'Alpha','platform'=>'android','client'=>'com.example.alpha','origin'=>'','enabled'=>true,'scopes'=>['config.read'],
    'daily'=>100,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false];
$projects->handle('application',$base+['version'=>$v(),'app'=>'alpha']+$input);
$projects->handle('application',$base+['version'=>$v(),'app'=>'beta','name'=>'Beta','client'=>'com.example.beta']+$input);
$p=$projects->find('shop','prod');
$alpha=$projects->platform()->app($p['id'],'alpha');$beta=$projects->platform()->app($p['id'],'beta');
$keyed=fn(array $list)=>array_combine(array_map(fn($s)=>$s['app'] ?? '',$list),$list);
$fill=function (Store $s,int $users,int $docs) {
    $s->query("INSERT OR IGNORE INTO collections(name,schema_json) VALUES('notes','{}')");
    for ($i=0;$i<$users;$i++) $s->query('INSERT INTO users(id,email,name,password,created) VALUES(?,?,?,?,?)',['u'.$i.bin2hex(random_bytes(3)),bin2hex(random_bytes(4)).'@x.test','U','x',time()]);
    for ($i=0;$i<$docs;$i++) $s->query("INSERT INTO documents(id,collection,subject,data,updated) VALUES(?,'notes','u0','{}',?)",[bin2hex(random_bytes(8)),time()]);
};
$fill($projects->storeFor($p,$alpha,'data'),1,5);
$fill($projects->storeFor($p,$beta,'data'),2,1);
// Before any backup: the overview names every store that holds data and has no backup.
$over=$projects->handle('view',$base+['section'=>'overview']);
$missing=fn($o)=>array_values(array_map(fn($s)=>$s['app'],array_filter($o['backup_stores'],fn($s)=>$s['has_data'] && !$s['backup'])));
verify($missing($over)===['alpha','beta'],'overview lists the private stores without a backup');
// Environment scope (no target): one backup per store, each reporting its counts.
$made=$projects->handle('backup',$base+['version'=>$v()]);
verify(isset($made['digest'],$made['kept']) && array_key_exists('dropped',$made),'old reply fields kept');
$by=$keyed($made['stores']);
verify(count($made['stores'])===3 && $made['stores'][0]['app']===null && array_keys($by)===['','alpha','beta'],'shared plus two private stores backed up');
$a=array_values(array_filter($made['stores'],fn($s)=>$s['app']==='alpha'))[0];
$b=array_values(array_filter($made['stores'],fn($s)=>$s['app']==='beta'))[0];
verify($a['users']===1 && $a['documents']===5 && $b['users']===2 && $b['documents']===1,'counts reported per store');
// The files on disk really hold the data.
$alphaBackup=new Store($projects->location($p,$alpha,'data').'.backup');
verify($alphaBackup->one('SELECT count(*) n FROM users')['n']===1 && $alphaBackup->one('SELECT count(*) n FROM documents')['n']===5,'alpha backup file holds 1 user and 5 documents');
verify(hash_file('sha256',$alphaBackup->path)===$a['digest'],'digest matches the file');
unset($alphaBackup);
verify($missing($projects->handle('view',$base+['section'=>'overview']))===[],'warning cleared only when all stores are covered');
// A new app with data and no backup brings the warning back.
$projects->handle('application',$base+['version'=>$v(),'app'=>'gamma','name'=>'Gamma','client'=>'com.example.gamma']+$input);
$gamma=$projects->platform()->app($p['id'],'gamma');
$fill($projects->storeFor($p,$gamma,'data'),1,0);
verify($missing($projects->handle('view',$base+['section'=>'overview']))===['gamma'],'a new store without a backup is named');
// Recovery lists backups per store with counts, so an empty one is obvious.
$rec=$projects->handle('view',$base+['section'=>'recovery']);
$sets=$keyed($rec['backup_sets']);
verify($sets['alpha']['backups'][0]['documents']===5 && $sets['alpha']['backups'][0]['users']===1 && $sets['alpha']['backups'][0]['digest']===$a['digest'],'recovery lists alpha with counts');
verify($sets['gamma']['backups']===[] && $sets['gamma']['live']['users']===1,'gamma has data and no backup');
// Download with a target finds that store's backup; without the target it is still refused.
$open=$projects->backupDownload($base+['target'=>'alpha','digest'=>$a['digest']]);
verify($open['bytes']>0 && $open['digest']===$a['digest'] && str_contains($open['name'],'alpha'),'download with target');
fclose($open['handle']);
verify(refused(fn()=>$projects->backupDownload($base+['digest'=>$a['digest']]),'wrong_digest'),'shared scope does not see alpha backups');
// Restore of one app leaves the others untouched.
$fill($projects->storeFor($p,$alpha,'data'),0,3);$fill($projects->storeFor($p,$beta,'data'),0,4);
$projects->handle('settings',$base+['version'=>$v(),'name'=>'Shop','enabled'=>false,'quota'=>5,'services'=>['config','auth','database','storage']]);
$probe=new class($control,$root) implements Db {
    public int $copies=0;
    public bool $race=false;
    public function __construct(private Db $inner,private string $root) {}
    public function query(string $sql,array $values=[]): \PDOStatement { return $this->inner->query($sql,$values); }
    public function rows(string $sql,array $values=[]): array { return $this->inner->rows($sql,$values); }
    public function one(string $sql,array $values=[]): ?array { return $this->inner->one($sql,$values); }
    public function atomic(callable $work): mixed { verify(count(glob($this->root.'*.tmp'))===$this->copies,'copies staged before console transaction');
        if ($this->race) $this->inner->query('UPDATE projects SET version=version+1');
        return $this->inner->atomic($work); }
    public function has(string $kind,string $name): bool { return $this->inner->has($kind,$name); }
    public function hasColumn(string $table,string $column): bool { return $this->inner->hasColumn($table,$column); }
    public function check(): string { return $this->inner->check(); }
};
$projects=new Projects($probe,$root,str_repeat('k',64));
$probe->copies=2;
$projects->handle('restore',$base+['version'=>$v(),'target'=>'alpha','digest'=>$a['digest']]);
verify($projects->storeFor($p,$alpha,'data')->one('SELECT count(*) n FROM documents')['n']===5,'alpha restored to 5 documents');
verify($projects->storeFor($p,$beta,'data')->one('SELECT count(*) n FROM documents')['n']===5,'beta keeps its 1+4 documents');
// A targeted backup still makes exactly one backup and says which store.
$probe->copies=1;
$one=$projects->handle('backup',$base+['version'=>$v(),'target'=>'beta']);
verify(count($one['stores'])===1 && $one['stores'][0]['app']==='beta' && $one['stores'][0]['documents']===5,'targeted backup');
$probe->race=true;
$before=$control->one('SELECT count(*) n FROM audit');
verify(refused(fn()=>$projects->handle('backup',$base+['version'=>$v(),'target'=>'beta']),'stale'),'stale during copy');
verify(!glob($root.'*.tmp') && !is_file($projects->location($p,$beta,'data').'.3.backup') &&
    $before===$control->one('SELECT count(*) n FROM audit'),'no stale publication or audit');
echo "PASS environment backup: every private store, per-store counts, download by target, overview warning, isolated restore\n";
