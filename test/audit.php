<?php
declare(strict_types=1);
// Regression tests for docs/AUDIT-API.md. One section per finding. Runs on SQLite, or on MariaDB/MySQL when database.default.* is set.
use App\Cloud\{Control,Store,Fault,Meter,Projects,MysqlStore,Identity,Flags};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function denied(callable $f,string $code):bool { try { $f(); return false; } catch (Fault $e) { return $e->getMessage()===$code; } }
$root=sys_get_temp_dir().'/aud'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$control=Control::init($root.'control');
$projects=new Projects($control,$root,str_repeat('s',64));
$projects->handle('create',['project'=>'au','env'=>'prod','name'=>'Audit']);
$version=fn()=>$projects->find('au','prod')['version'];
$app=function (string $slug,array $over=[]) use ($projects,$version) {
    $projects->handle('application',$over+['project'=>'au','env'=>'prod','version'=>$version(),'app'=>$slug,'edit'=>false,'name'=>$slug,'platform'=>'server','client'=>$slug,'origin'=>'',
        'enabled'=>true,'scopes'=>['config.read'],'daily'=>100,'storage_mb'=>1,'ai_daily'=>5,'ai_budget'=>1000,'mail_daily'=>5,'share_auth'=>false,'share_data'=>false]);
    return $projects->platform()->app($projects->find('au','prod')['id'],$slug);
};

// A1. MySQL 8 has no CAST(x AS INTEGER); the translation must use SIGNED. SQLite and MariaDB accept both.
verify(str_contains(MysqlStore::translate('SELECT 1 FROM sessions WHERE seen+idle>CAST(? AS INTEGER)'),'AS SIGNED'),'A1 cast');
verify(!str_contains(MysqlStore::translate('SELECT CAST(? AS INTEGER) n'),'INTEGER'),'A1 cast 2');

// A2. Invalid UTF-8 never enters a stored text (a file name from a native client would make every later listing fail to encode).
verify(denied(fn()=>Fault::text("bad\xff.png",140),'invalid_input'),'A2 invalid utf8');
verify(Fault::text('ملف.png',140)==='ملف.png','A2 arabic accepted');

// A3. After a restore the change feed continues above the sequence numbers clients already hold and reports the rollback.
$act=fn($a,$in=[])=>$projects->handle($a,['project'=>'au','env'=>'prod','version'=>$version()]+$in);
$act('settings',['name'=>'Audit','enabled'=>true,'services'=>['database'],'quota'=>5]);
$sync=$app('sync',['scopes'=>['documents.read','documents.write']]);
$p=$projects->find('au','prod');
$store=$projects->storeFor($p,$sync,'data');
$projects->database($store,null)->define(['name'=>'notes','schema'=>['title'=>'string']]);
$alice=fn()=>$projects->database(new Store($store->path),'alice');
$note=fn(string $t)=>(object)['title'=>$t];
$a1=$alice()->documents('notes',['op'=>'create','data'=>$note('one')])['id'];
$a2=$alice()->documents('notes',['op'=>'create','data'=>$note('two')])['id'];
$backup=$act('backup',['target'=>'sync']);
$a3=$alice()->documents('notes',['op'=>'create','data'=>$note('three')])['id'];
$alice()->documents('notes',['op'=>'delete','id'=>$a1,'revision'=>1]);
$cursor=$alice()->documents('notes',['op'=>'changes','after'=>0])['cursor'];
verify($cursor>=4,'A3 cursor');
$act('settings',['name'=>'Audit','enabled'=>false,'services'=>['database'],'quota'=>5]);
$act('restore',['target'=>'sync','digest'=>$backup['digest']]);
$feed=$alice()->documents('notes',['op'=>'changes','after'=>$cursor]);
$by=[];
foreach ($feed['changes'] as $c) $by[$c['id']]=$c;
verify(isset($by[$a1]) && !$by[$a1]['deleted'] && $by[$a1]['data']->title==='one','A3 deleted-then-restored document is announced');
verify(isset($by[$a2]) && !$by[$a2]['deleted'],'A3 restored document is announced');
verify(isset($by[$a3]) && $by[$a3]['deleted'],'A3 document that only existed live is a tombstone');
verify(min(array_column($feed['changes'],'seq'))>$cursor,'A3 sequence continues above the old cursor');
$act('settings',['name'=>'Audit','enabled'=>true,'services'=>['database'],'quota'=>5]);
$a4=$alice()->documents('notes',['op'=>'create','data'=>$note('four')])['id'];
$after=$alice()->documents('notes',['op'=>'changes','after'=>$feed['cursor']]);
verify(count($after['changes'])===1 && $after['changes'][0]['id']===$a4 && $after['changes'][0]['seq']>$feed['cursor'],'A3 new writes after the restore are visible');

// A4. Deleting an account that several apps share (share_auth) also removes that person's data held by the sibling apps.
$sa=$app('sib-a',['platform'=>'android','client'=>'app.sib.a','scopes'=>['documents.read','documents.write','auth.start'],'share_auth'=>true]);
$sb=$app('sib-b',['platform'=>'android','client'=>'app.sib.b','scopes'=>['documents.read','documents.write','auth.start'],'share_auth'=>true]);
$p=$projects->find('au','prod');
$authStore=$projects->storeFor($p,$sa,'auth');
$dataA=$projects->storeFor($p,$sa,'data');
$dataB=$projects->storeFor($p,$sb,'data');
verify($authStore->path===$projects->storeFor($p,$sb,'auth')->path && $dataA->path!==$dataB->path,'A4 setup');
$me=Identity::handle($authStore,'register',['email'=>'gone@example.com','password'=>'a-long-enough-pass'],'');
foreach ([$dataA,$dataB] as $d) {
    $projects->database($d,null)->define(['name'=>'notes','schema'=>['title'=>'string']]);
    $projects->database($d,$me['id'])->documents('notes',['op'=>'create','data'=>(object)['title'=>'mine']]);
    $other=bin2hex(random_bytes(16));
    $projects->database($d,$other)->documents('notes',['op'=>'create','data'=>(object)['title'=>'theirs']]);
}
$remote=[];
Identity::delete($authStore,$dataA,$me['access'],['password'=>'a-long-enough-pass'],
    function ($id) use ($projects,$p,$sa,&$remote) { $projects->purgeAccount($p,$sa,$id,function ($each) use (&$remote) { $remote[]=$each['slug']; }); });
foreach ([$dataA,$dataB] as $d) {
    verify($d->one("SELECT count(*) n FROM documents WHERE subject=?",[$me['id']])['n']===0,'A4 documents of the deleted person are gone');
    verify($d->one('SELECT count(*) n FROM documents')['n']===1,'A4 other people keep their documents');
}
verify($remote===['sib-a','sib-b'],'A4 R2 purge runs for each sharing app '.json_encode($remote));
verify($authStore->one('SELECT count(*) n FROM users WHERE id=?',[$me['id']])['n']===0,'A4 account removed');

echo "PASS audit regressions\n";
