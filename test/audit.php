<?php
declare(strict_types=1);
// Regression tests for docs/AUDIT-API.md. One section per finding. Runs on SQLite, or on MariaDB/MySQL when database.default.* is set.
use App\Cloud\{Control,Store,Fault,Meter,Projects,MysqlStore,Identity,Flags};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function denied(callable $f,string $code):bool { try { $f(); return false; } catch (Fault $e) { return $e->getMessage()===$code; } }
if (($argv[1] ?? '')==='worker') {
    [$wroot,$wapp,$start]=json_decode(stream_get_contents(STDIN),true);
    $wdb=Control::configured() ? Control::open($wroot) : new Store($wroot.'control');
    while (microtime(true)<$start) usleep(500);
    try { (new Meter($wdb,$wapp))->reserve('requests',5); exit(0); }
    catch (Fault $e) { exit($e->getMessage()==='daily_limit' ? 1 : 2); }
}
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

// A5. A number flag of 1e999 decodes to INF; it is a validation error, not a 503 from json_encode.
$inf=json_decode('{"draft":[{"key":"ratio","type":"number","default":1e999,"rules":[]}]}',true)['draft'];
verify(denied(fn()=>Flags::compile($inf),'invalid_type'),'A5 INF default');
verify(is_string(Flags::compile([['key'=>'ratio','type'=>'number','default'=>1.5,'rules'=>[]]])),'A5 finite default');

// A6. Daily caps tell the client when they reset (00:00 UTC) instead of a flat 60 seconds.
$m=$app('caps',['daily'=>1,'ai_daily'=>1,'ai_budget'=>10]);
$meter=new Meter($control,$m);
$meter->reserve('requests',1);
try { $meter->reserve('requests',1); verify(false); } catch (Fault $e) { verify($e->getMessage()==='daily_limit' && $e->details['retry_after']===86400-time()%86400,'A6 daily retry_after'); }
$meter->reserve('ai',1,10);
try { $meter->reserve('ai',5,1); verify(false); } catch (Fault $e) { verify($e->getMessage()==='ai_budget' && ($e->details['retry_after'] ?? 0)>0,'A6 budget retry_after'); }

// A7. Mail templates written in Arabic at the documented maximum must fit the control column (a TEXT column holds 64 KB, JSON escapes each letter to 6 bytes).
$long=str_repeat('م',3990).' {{code}}';
$tpl=fn($key)=>['subject'=>str_repeat('ع',170),'text'=>$key==='message'?str_repeat('م',3990).' {{text}}':$long];
$ownerApp=$app('mailer',['scopes'=>['config.read']]);
\App\Cloud\TransactionalMail::save($control,$ownerApp['pid'],'mailer',['provider'=>'smtp','sender'=>'a@example.com','per_minute'=>5,'retries'=>0,
    'templates'=>['reset'=>$tpl('reset'),'verify'=>$tpl('verify'),'message'=>$tpl('message')]]);
$saved=$control->one('SELECT templates FROM email_settings WHERE pid=? AND app=?',[$ownerApp['pid'],'mailer'])['templates'];
verify(json_decode($saved,true)['reset']['text']===$long,'A7 templates round-trip');

// A8. Rate-limit files: a corrupt file does not lock its bucket out, and a parallel request waits a few ms instead of getting a 503.
$bucket=$root.'rate-'.substr(hash('sha256',"grp\0client"),0,2);
file_put_contents($bucket,'{"truncated":[');
\App\Cloud\Budget::check($root,'grp','client',5);
verify(json_decode(file_get_contents($bucket),true)!==null,'A8 corrupt file replaced');
$holder=proc_open([PHP_BINARY,'-r','$f=fopen($argv[1],"c+");flock($f,LOCK_EX);fwrite(STDOUT,"held\n");usleep(150000);'.'',$bucket],[1=>['pipe','w']],$pipes);
fgets($pipes[1]);
$t=microtime(true);
\App\Cloud\Budget::check($root,'grp','client',5);
verify(microtime(true)-$t>0.05,'A8 waited for the lock');
proc_close($holder);

// A9. A mail refused by the daily cap can be retried with the same request id once there is room; a possibly-delivered one cannot.
$mailApp=$app('mailcap',['mail_daily'=>1]);
$fake=new class implements \App\Cloud\EmailAdapter {
    public int $sent=0;
    public function deliver(string $from,string $to,string $subject,string $text,string $request): string { return 'm'.(++$this->sent); }
};
$mailer=new \App\Cloud\TransactionalMail($control,new \App\Cloud\Connectors($control,str_repeat('s',64)),new \App\Cloud\ProviderHttp(),str_repeat('s',64),$fake);
\App\Cloud\TransactionalMail::save($control,$mailApp['pid'],'mailcap',['provider'=>'smtp','sender'=>'a@example.com','per_minute'=>9,'retries'=>0,
    'templates'=>\App\Cloud\TransactionalMail::TEMPLATES]);
$msg=fn($id)=>['to'=>'to@example.com','request_id'=>$id,'subject'=>'s','text'=>'t'];
$mailer->send($mailApp,$msg('first-request-id'));
verify(denied(fn()=>$mailer->send($mailApp,$msg('second-request-id')),'daily_limit'),'A9 cap refuses');
verify($mailer->send(['mail_daily'=>5]+$mailApp,$msg('second-request-id'))['id']==='m2' && $fake->sent===2,'A9 limited request retried');
$flaky=new class implements \App\Cloud\EmailAdapter { public function deliver(string $from,string $to,string $subject,string $text,string $request): string { throw new Fault('mail_failed',502); } };
$mailer2=new \App\Cloud\TransactionalMail($control,new \App\Cloud\Connectors($control,str_repeat('s',64)),new \App\Cloud\ProviderHttp(),str_repeat('s',64),$flaky);
verify(denied(fn()=>$mailer2->send(['mail_daily'=>9]+$mailApp,$msg('third-request-id')),'mail_failed'),'A9 smtp failure');
verify(denied(fn()=>$mailer->send(['mail_daily'=>9]+$mailApp,$msg('third-request-id')),'request_conflict'),'A9 smtp failure may have been delivered: conflict kept');

// A10. A provider 4xx was never billed: the AI reservation is returned. A timeout (no status) keeps it.
$aiApp=$app('aiapp',['ai_daily'=>9,'ai_budget'=>100000000]);
$vault=new \App\Cloud\Connectors($control,str_repeat('s',64));
$vault->save($aiApp['pid'],['service'=>'openai','enabled'=>true,'secret'=>'sk-test-0123456789']);
\App\Cloud\Ai::save($control,$aiApp['pid'],'aiapp',['alias'=>'main','provider'=>'openai','model'=>'gpt-test','price_in'=>100,'price_out'=>100,'max_output'=>500,'enabled'=>true]);
$failWith=fn(array $details)=>new class($details) extends \App\Cloud\ProviderHttp { public function __construct(private array $d) {} public function send(string $u,string $m,string $b,array $h=[],?string $a=null): string { throw new Fault('provider_unavailable',502,$this->d); } };
$cost=fn()=>(int)$control->one("SELECT coalesce(sum(cost),0) n FROM usage_daily WHERE app='aiapp' AND metric='ai'")['n'];
verify(denied(fn()=>(new \App\Cloud\Ai($control,$vault,$failWith(['provider_status'=>401])))->generate($aiApp,['route'=>'main','prompt'=>'hi']),'provider_unavailable'),'A10 raises');
verify($cost()===0,'A10 4xx refunds the reservation');
verify(denied(fn()=>(new \App\Cloud\Ai($control,$vault,$failWith([])))->generate($aiApp,['route'=>'main','prompt'=>'hi']),'provider_unavailable'),'A10 raises');
verify($cost()>0,'A10 a timeout keeps the reservation');

// A11. Owner inputs of the wrong type are validation errors, never a TypeError (503): a non-string section, an out-of-range id or revision.
$pr=['project'=>'au','env'=>'prod'];
foreach ([[], true, 1.5, ['a'=>1]] as $bad) {
    verify(denied(fn()=>$projects->handle('view',$pr+['section'=>$bad]),'invalid_input'),'A11 view section');
}
verify(denied(fn()=>$act('withdraw',['id'=>1.18e21]),'not_found'),'A11 withdraw huge id');
verify(denied(fn()=>$act('rollback',['revision'=>1.18e21]),'unknown_revision'),'A11 rollback huge revision');

// A12. A non-scalar schema_version is a conflict (409), not an "Array to string" 503.
verify(denied(fn()=>$alice()->documents('notes',['op'=>'list','schema_version'=>[1]]),'stale'),'A12 schema_version array');

// A13. Eight processes reserving at the same instant against a cap of 5: exactly 5 pass, the rest get daily_limit, none gets another error.
$race=$app('racecap',['daily'=>5]);
$start=microtime(true)+1.0;
$workers=[];
for ($i=0;$i<8;$i++) {
    $workers[]=$w=proc_open([PHP_BINARY,__FILE__,'worker'],[0=>['pipe','r']],$pipes);
    fwrite($pipes[0],json_encode([$root,$race,$start]));fclose($pipes[0]);
}
$codes=array_map('proc_close',$workers);
sort($codes);
verify($codes===[0,0,0,0,0,1,1,1],'A13 '.json_encode($codes));
verify((int)$control->one("SELECT count FROM usage_daily WHERE app='racecap' AND metric='requests'")['count']===5,'A13 counter');

// A14. MySQL: while another connection holds the writer lock, atomic() gives up with a retryable busy (503) instead of hanging or failing raw.
if ($control instanceof MysqlStore) {
    $holder=Control::open($root);
    verify((int)$holder->one("SELECT GET_LOCK('elmahdi-cloud-control',1) l")['l']===1,'A14 lock taken');
    $t=microtime(true);
    try { $control->atomic(fn()=>1); verify(false,'A14 should be busy'); } catch (Fault $e) { verify($e->getMessage()==='busy' && $e->getCode()===503,'A14 busy'); }
    verify(microtime(true)-$t<8,'A14 bounded wait');
    $holder->one("SELECT RELEASE_LOCK('elmahdi-cloud-control') l");
    verify($control->atomic(fn()=>'again')==='again','A14 usable again');
}

echo "PASS audit regressions\n";
