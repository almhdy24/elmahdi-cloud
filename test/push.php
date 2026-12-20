<?php
declare(strict_types=1);
// Push notifications: devices, topics, opt-out, audiences, chunked sending, FCM answers, OAuth cache, limits.
// Runs on SQLite, or on MariaDB when database.default.* is set. No network: the provider is a fake behind ProviderHttp.
use App\Cloud\{Control,Fault,Projects,Push,PushAdmin,Fcm,Connectors,ProviderHttp,Idempotency,Meter};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function refused(callable $f,string $code,?int $status=null):bool {
    try { $f(); return false; } catch (Fault $e) { return $e->getMessage()===$code && ($status===null || $e->getCode()===$status); }
}
function key64(int $i): string { return hash('sha256','installation'.$i); }

$secret=str_repeat('k',64);
$root=sys_get_temp_dir().'/push'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$t=1000.0;   // fake clock for the time budget
$sleeps=[];

// ---- a fake FCM and OAuth server behind ProviderHttp -------------------------------------------------------------
$rsa=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($rsa,$pem);
$public=openssl_pkey_get_details($rsa)['key'];
function credential(string $pem,string $project='demo-project'): string {
    return json_encode(['type'=>'service_account','project_id'=>$project,'private_key_id'=>str_repeat('ab',20),'private_key'=>$pem,
        'client_email'=>'firebase-adminsdk-x1@'.$project.'.iam.gserviceaccount.com','client_id'=>'1','token_uri'=>'https://oauth2.googleapis.com/token']);
}
$http=new class($public,$t) extends ProviderHttp {
    public array $oauth=[],$sent=[],$claims=[];
    public ?\Closure $rule=null;
    public ?\Closure $each=null;
    public int $issued=0,$validFrom=1,$expiresIn=3600,$transport=0;
    public function __construct(private string $public,public $time) {}
    public function exchange(string $url,string $method,string $body,array $headers=[],int $timeout=10): array {
        if ($this->each) ($this->each)();
        return $this->serve($url,$method,$body,$headers,$timeout);
    }
    private function serve(string $url,string $method,string $body,array $headers,int $timeout): array {
        $this->guard($url);   // the real allow-list applies to the fake too
        $this->transport++;
        if ($url===Fcm::TOKEN_URL) {
            parse_str($body,$form);
            if (($form['grant_type'] ?? '')!=='urn:ietf:params:oauth:grant-type:jwt-bearer') return ['status'=>400,'body'=>'{"error":"unsupported_grant_type"}','retry_after'=>null];
            [$h,$c,$s]=explode('.',$form['assertion']);
            $d=fn($x)=>base64_decode(strtr($x,'-_','+/'));
            if (openssl_verify($h.'.'.$c,$d($s),$this->public,OPENSSL_ALGO_SHA256)!==1) return ['status'=>400,'body'=>'{"error":"invalid_grant"}','retry_after'=>null];
            $this->claims=['header'=>json_decode($d($h),true),'claims'=>json_decode($d($c),true),'headers'=>$headers];
            $this->oauth[]=$this->claims;
            $this->issued++;
            return ['status'=>200,'body'=>json_encode(['access_token'=>'ya29.fake'.$this->issued,'expires_in'=>$this->expiresIn,'token_type'=>'Bearer']),'retry_after'=>null];
        }
        $bearer=''; $type='';
        foreach ($headers as $line) { if (str_starts_with($line,'Authorization: Bearer ')) $bearer=substr($line,22); if (str_starts_with($line,'Content-Type:')) $type=$line; }
        if ($bearer!=='ya29.fake'.$this->issued || $this->issued<$this->validFrom) return ['status'=>401,'body'=>'{"error":{"code":401,"status":"UNAUTHENTICATED"}}','retry_after'=>null];
        $msg=json_decode($body,true);
        $this->sent[]=['url'=>$url,'body'=>$body,'msg'=>$msg,'type'=>$type,'timeout'=>$timeout];
        if ($this->rule && ($r=($this->rule)($msg,count($this->sent),$body))!==null) return $r+['retry_after'=>null];
        return ['status'=>200,'body'=>'{"name":"projects/demo-project/messages/x"}','retry_after'=>null];
    }
    public function exchangeMany(array $requests,int $timeout=10): array {
        if ($this->each) ($this->each)();   // one round of parallel requests costs one round trip
        return array_map(fn($r)=>$this->serve($r['url'],$r['method'],$r['body'],$r['headers'],$timeout),$requests);
    }
    public function check(string $url): void { $this->guard($url); }
};
$http->each=function () use (&$t) { };
$clock=function () use (&$t) { return $t; };
$sleep=function (float $s) use (&$sleeps,&$t) { $sleeps[]=$s; $t+=$s; };

// ---- project, app, keys ------------------------------------------------------------------------------------------
$control=Control::init($root.'control');
$projects=new Projects($control,$root,$secret,$http);
$projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
function v(Projects $projects): int { return $projects->find('shop','prod')['version']; }
function base(Projects $projects): array { return ['project'=>'shop','env'=>'prod','version'=>v($projects)]; }
$app=['edit'=>false,'name'=>'Demo','platform'=>'android','client'=>'com.example.demo','origin'=>'','enabled'=>true,'scopes'=>['config.read','push.register'],
    'daily'=>100000,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false];
$publicKey=$projects->handle('application',base($projects)+['app'=>'demo']+$app)['secret'];
$projects->handle('application',base($projects)+['app'=>'plain']+['name'=>'Plain','client'=>'com.example.plain','scopes'=>['config.read']]+$app);
$p=$projects->find('shop','prod');
$demo=$projects->platform()->app($p['id'],'demo');
$pid=$p['id'];
verify($projects->authorize($p,$publicKey,'push','push.register',$demo)==='public','public key with push.register');
verify(refused(fn()=>$projects->authorize($p,$publicKey,'push','push.register',$projects->platform()->app($pid,'plain')),'denied',403),'app without the scope');
verify(refused(fn()=>$projects->handle('issue',base($projects)+['app'=>'demo','kind'=>'server','scopes'=>['push.register']]),'invalid_scope'),'server keys never hold push.register');
verify(refused(fn()=>$projects->handle('application',base($projects)+['app'=>'bad']+['name'=>'Bad','client'=>'com.example.bad','scopes'=>['push.registr']]+$app),'invalid_scope'),'unknown scope refused');
$serverOther=$projects->handle('issue',base($projects)+['app'=>'demo','kind'=>'server','scopes'=>['config.read']])['secret'];
verify(refused(fn()=>$projects->authorize($p,$serverOther,'push','push.register',$demo),'denied',403),'a key without the scope');
echo "ok scopes\n";

$push=fn()=>new Push($control,$projects->find('shop','prod'),$projects->platform()->app($pid,'demo'),$secret);
function reg(callable $push,int $i,string $token,array $more=[],?string $subject=null): array {
    return $push()->handle('register',['token'=>$token]+$more+['platform'=>'android','app_version'=>'1.2.0','locale'=>'ar-SD'],key64($i),$subject);
}
function tok(string $label): string { return 'fcm-'.$label.'-'.str_repeat('x',30); }
function devices(\App\Cloud\Db $db,string $pid): int { return $db->one('SELECT count(*) n FROM push_devices WHERE pid=? AND app=?',[$pid,'demo'])['n']; }

// ---- register: idempotent, validated -----------------------------------------------------------------------------
$r=reg($push,1,tok('a'));
verify($r==['registered'=>true,'enabled'=>true,'tokens'=>1,'topics'=>[]],'first register '.json_encode($r));
reg($push,1,tok('a'));
verify(devices($control,$pid)===1,'register twice keeps one row');
$row=$control->one('SELECT * FROM push_devices WHERE pid=?',[$pid]);
verify($row['installation']!==key64(1) && strlen($row['installation'])===64 && $row['token_hash']===hash('sha256',tok('a')),'installation id is not the raw key');
verify(!str_contains(json_encode($control->rows('SELECT * FROM push_devices')),key64(1)),'raw installation key not stored');
verify($row['vkey']==='000001.000002.000000.000000' && $row['subject']===null,'version key and no account');
foreach ([['token'=>'short'],['token'=>str_repeat('a',4097)],['token'=>'has space '.str_repeat('a',30)],['token'=>5]] as $bad) {
    verify(refused(fn()=>$push()->handle('register',$bad+['platform'=>'android'],key64(1),null),'invalid_token'),'bad token '.json_encode($bad));
}
verify(refused(fn()=>reg($push,1,tok('a'),['platform'=>'blackberry']),'invalid_platform'),'platform');
verify(refused(fn()=>reg($push,1,tok('a'),['app_version'=>'v1']),'invalid_version'),'version');
verify(refused(fn()=>reg($push,1,tok('a'),['locale'=>'<script>']),'invalid_locale'),'locale');
verify(refused(fn()=>reg($push,1,tok('a'),['email'=>'a@b.c']),'invalid_input'),'unknown field');
verify(refused(fn()=>$push()->handle('register',['token'=>tok('a'),'platform'=>'android'],'nothex',null),'installation_required'),'installation key');
verify(refused(fn()=>$push()->handle('nonsense',[],key64(1),null),'unknown_action',404),'unknown part');
reg($push,1,str_repeat('T',4096));   // the longest accepted token
verify(strlen($control->one('SELECT token FROM push_devices WHERE token_hash=?',[hash('sha256',str_repeat('T',4096))])['token'])===4096,'4096 byte token stored whole');
$push()->handle('unregister',['token'=>str_repeat('T',4096)],key64(1),null);
echo "ok register\n";

// ---- per installation cap, token moves ---------------------------------------------------------------------------
foreach (['b','c','d'] as $i=>$l) { $control->query('UPDATE push_devices SET seen=seen-1000'); reg($push,1,tok($l)); }
$have=array_column($control->rows('SELECT token_hash FROM push_devices WHERE pid=? AND installation=? ORDER BY id',[$pid,$row['installation']]),'token_hash');
verify(count($have)===3 && !in_array(hash('sha256',tok('a')),$have,true) && in_array(hash('sha256',tok('d')),$have,true),'fourth token evicts the least recently seen');
$push()->handle('topics',['subscribe'=>['news']],key64(1),null);
$r=reg($push,2,tok('d'));
verify($r['tokens']===1,'moved token counts for the new installation');
verify($control->one('SELECT count(*) n FROM push_devices WHERE token_hash=?',[hash('sha256',tok('d'))])['n']===1,'a token exists once');
verify($control->one('SELECT installation FROM push_devices WHERE token_hash=?',[hash('sha256',tok('d'))])['installation']!==$row['installation'],'token moved');
verify($push()->handle('topics',['subscribe'=>['news']],key64(1),null)['topics']===['news'],'old installation keeps its topics while it has tokens');
$push()->handle('unregister',[],key64(2),null);
verify(devices($control,$pid)===2,'unregister without a token removes the installation');
verify($push()->handle('unregister',['token'=>tok('b')],key64(2),null)['removed']===0,'another installation cannot remove a token');
verify($push()->handle('unregister',['token'=>tok('b')],key64(1),null)['removed']===1,'own token removed');
verify($push()->handle('unregister',['token'=>tok('b')],key64(1),null)['removed']===0,'unregister repeats safely');
$push()->handle('unregister',[],key64(1),null);
verify(devices($control,$pid)===0 && $control->one('SELECT count(*) n FROM push_topics')['n']===0,'topics go with the last token');
echo "ok cap and move\n";

// ---- topics ------------------------------------------------------------------------------------------------------
reg($push,3,tok('t3'));
verify(refused(fn()=>$push()->handle('topics',['subscribe'=>['news']],key64(9),null),'not_registered',404),'topics need a registered device');
verify($push()->handle('topics',['subscribe'=>['news','offers_2026','beta-testers']],key64(3),null)['topics']===['beta-testers','news','offers_2026'],'subscribe');
verify($push()->handle('topics',['subscribe'=>['news'],'unsubscribe'=>['offers_2026']],key64(3),null)['topics']===['beta-testers','news'],'subscribe is idempotent, unsubscribe');
foreach (['Upper','a@b.com','x','has space','1abc','a'.str_repeat('b',40),'call_0912345678','0123456789abcdef0123456789abcdef',123] as $bad) {
    verify(refused(fn()=>$push()->handle('topics',['subscribe'=>[$bad]],key64(3),null),'invalid_topic'),'topic '.json_encode($bad));
}
verify(refused(fn()=>$push()->handle('topics',['subscribe'=>['news'],'unsubscribe'=>['news']],key64(3),null),'invalid_topic'),'same topic on both sides');
verify(refused(fn()=>$push()->handle('topics',[],key64(3),null),'invalid_input'),'empty body');
verify(refused(fn()=>$push()->handle('topics',['subscribe'=>array_map(fn($i)=>'topic'.chr(97+$i),range(0,20))],key64(3),null),'invalid_topic'),'21 in one call');
$many=array_map(fn($i)=>'topic-'.chr(97+$i),range(0,17));   // 18 more: 2 + 18 = 20
verify(count($push()->handle('topics',['subscribe'=>$many],key64(3),null)['topics'])===20,'exactly 20 allowed');
verify(refused(fn()=>$push()->handle('topics',['subscribe'=>['one-more']],key64(3),null),'topic_limit'),'21st topic refused');
verify(count($push()->handle('topics',['unsubscribe'=>['one-more']],key64(3),null)['topics'])===20,'refused subscribe rolled back');
$r=reg($push,3,tok('t3'),['topics'=>['news']]);
verify(count($r['topics'])===20,'register with topics');
echo "ok topics\n";

// ---- opt-out -----------------------------------------------------------------------------------------------------
verify($push()->handle('preferences',['enabled'=>false],key64(3),null)['enabled']===false,'opt out');
verify(refused(fn()=>$push()->handle('preferences',['enabled'=>'no'],key64(3),null),'invalid_input'),'enabled must be a bool');
verify(refused(fn()=>$push()->handle('preferences',['enabled'=>true],key64(8),null),'not_registered',404),'preferences need a device');
$r=reg($push,3,tok('t3b'));
verify($r['enabled']===false && $control->one('SELECT min(enabled) e FROM push_devices WHERE installation=?',[$control->one('SELECT installation FROM push_devices LIMIT 1')['installation']])['e']===0,'a new token inherits the opt-out');
$admin=fn(?callable $c=null,?callable $s=null)=>new PushAdmin($control,$projects->find('shop','prod'),$projects->platform(),new Connectors($control,$secret),$http,$c ?? $clock,$s ?? $sleep);
$count=fn(mixed $aud)=>$admin()->handle('push-send',['app'=>'demo','audience'=>$aud,'dry_run'=>true]);
$all=$count(['type'=>'all']);
verify($all['audience']===0 && $all['opted_out']===2 && $all['allowed']===false,'opted-out devices are not in the audience '.json_encode($all));
$push()->handle('preferences',['enabled'=>true],key64(3),null);
verify($count(['type'=>'all'])['audience']===2,'opt in again');
$push()->handle('unregister',[],key64(3),null);
echo "ok opt-out\n";

// ---- audiences ---------------------------------------------------------------------------------------------------
// Installations 11..16: platform, version, account, topics.
$seed=[[11,'android','1.0.0','u1',['news']],[12,'android','1.5.0','u2',['news','beta']],[13,'ios','2.0.0','u1',['beta']],[14,'ios','2.1.3+7','u3',[]],[15,'web','',null,['news']],[16,'macos','10.0','u4',[]]];
foreach ($seed as [$i,$plat,$ver,$acct,$topics]) {
    reg($push,$i,tok('s'.$i),['platform'=>$plat,'app_version'=>$ver,'topics'=>$topics],$acct);
}
reg($push,12,tok('s12b'),['platform'=>'android','app_version'=>'1.5.0'],'u2');   // a second token for one installation
$push()->handle('preferences',['enabled'=>false],key64(16),null);
$inst=fn(int $i)=>hash_hmac('sha256','push/v1/'.$pid.'/'.key64($i),$secret);
$expect=[
    [['type'=>'all'],6],                       // 7 tokens, one opted out
    [['type'=>'topic','topic'=>'news'],4],     // 11, 12 (two tokens), 15
    [['type'=>'topic','topic'=>'beta'],3],
    [['type'=>'topic','topic'=>'nobody'],0],
    [['type'=>'platform','platform'=>'android'],3],
    [['type'=>'platform','platform'=>'ios'],2],
    [['type'=>'version','min'=>'1.5.0'],4],    // 12 (2), 13, 14; device 15 has no version
    [['type'=>'version','max'=>'1.5.0'],3],
    [['type'=>'version','min'=>'1.0.0','max'=>'1.5.0'],3],
    [['type'=>'version','min'=>'2.1','platform'=>'ios'],1],
    [['type'=>'version','min'=>'2.1.3','max'=>'2.1.3'],1],
    [['type'=>'account','account'=>'u1'],2],
    [['type'=>'account','account'=>'u2'],2],
    [['type'=>'account','account'=>'nobody'],0],
    [['type'=>'installation','installation'=>$inst(12)],2],
    [['type'=>'installation','installation'=>$inst(16)],0],
];
foreach ($expect as [$aud,$n]) verify($count($aud)['audience']===$n,'audience '.json_encode($aud).' expected '.$n.' got '.$count($aud)['audience']);
verify($count(['type'=>'all'])['installations']===5,'installations are counted');
foreach ([['type'=>'bogus'],['type'=>'topic'],['type'=>'topic','topic'=>'Bad Topic'],['type'=>'all','topic'=>'news'],['type'=>'platform','platform'=>'amiga'],['type'=>'version'],
          ['type'=>'version','min'=>'2.0','max'=>'1.0'],['type'=>'version','min'=>'x'],['type'=>'account','account'=>'a b'],['type'=>'installation','installation'=>'abc'],'all',null,[]] as $bad) {
    verify(refused(fn()=>$count($bad),'invalid_audience'),'bad audience '.json_encode($bad));
}
verify(refused(fn()=>$admin()->handle('push-send',['app'=>'ghost','audience'=>['type'=>'all'],'dry_run'=>true]),'unknown_app',404),'unknown app');
$v0=v($projects);
$admin()->handle('push-send',['app'=>'demo','audience'=>['type'=>'all'],'dry_run'=>true,'version'=>0]);
verify(v($projects)===$v0 && $control->one('SELECT count(*) n FROM push_messages')['n']===0,'a dry run changes nothing');
echo "ok audiences\n";

// ---- provider: vault, JWT, OAuth cache ---------------------------------------------------------------------------
$msg=['app'=>'demo','audience'=>['type'=>'all'],'title'=>'Hello','body'=>'World'];
$send=fn(array $more=[])=>$projects->handle('push-send',base($projects)+$more+$msg);
verify(refused(fn()=>$send(),'connector_disabled',503),'no provider configured');
foreach ([['not json'],[json_encode(['type'=>'user'])],[json_encode(['type'=>'service_account','project_id'=>'demo-project','client_email'=>'x@evil.com','private_key'=>$pem])],
          [str_replace('BEGIN PRIVATE KEY','BEGIN PUBLIC KEY',credential($pem))],[credential('-----BEGIN PRIVATE KEY-----'.base64_encode('junk').'-----END PRIVATE KEY-----')],[credential($pem,'Bad_Project')]] as [$bad]) {
    verify(refused(fn()=>$projects->handle('connector',base($projects)+['service'=>'fcm','enabled'=>true,'secret'=>$bad]),'invalid_secret'),'credential '.substr($bad,0,30));
}
$vault=new Connectors($control,$secret);
$vault->save($pid,['service'=>'fcm','enabled'=>true,'secret'=>credential($pem)]);
$view=json_encode($projects->platform()->view($pid,'providers'));
verify(str_contains($view,'demo-project') && str_contains($view,'iam.gserviceaccount.com') && !str_contains($view,'PRIVATE KEY') && !str_contains($view,base64_encode('x')),'providers view shows identity only');
verify(!str_contains(json_encode($control->rows('SELECT * FROM connectors')),'BEGIN PRIVATE KEY') && !str_contains(json_encode($control->rows('SELECT * FROM connectors')),substr($pem,40,30)),'private key sealed at rest');
$vault->save($pid,['service'=>'fcm','enabled'=>false,'secret'=>'']);
verify(refused(fn()=>$send(),'connector_disabled',503),'disabled provider');
$vault->save($pid,['service'=>'fcm','enabled'=>true,'secret'=>'']);
verify(json_decode($vault->read($pid,'fcm')['secret'],true)['project_id']==='demo-project','re-enable keeps the key');
verify(refused(fn()=>(new Connectors($control,$secret))->save('other',['service'=>'fcm','enabled'=>true,'secret'=>'']),'secret_required'),'no key to keep');
// JWT shape and cache
$test=fn()=>$projects->handle('push-test',['project'=>'shop','env'=>'prod']);
$r=$test();
verify($r==['validated'=>true,'project_id'=>'demo-project','client_email'=>'firebase-adminsdk-x1@demo-project.iam.gserviceaccount.com'],'test result');
$c=$http->oauth[0];
verify($c['header']['alg']==='RS256' && $c['header']['typ']==='JWT' && $c['header']['kid']===str_repeat('ab',20),'jwt header');
verify($c['claims']['iss']==='firebase-adminsdk-x1@demo-project.iam.gserviceaccount.com' && $c['claims']['scope']===Fcm::SCOPE && $c['claims']['aud']===Fcm::TOKEN_URL
    && $c['claims']['exp']-$c['claims']['iat']===3600 && abs($c['claims']['iat']-time())<5,'jwt claims');
verify($c['headers']===['Content-Type: application/x-www-form-urlencoded'],'token request type');
$last=end($http->sent);
verify($last['url']==='https://fcm.googleapis.com/v1/projects/demo-project/messages:send' && $last['msg']['validate_only']===true && isset($last['msg']['message']['topic']),'validate-only send to a topic');
$test();$test();
verify(count($http->oauth)===1,'token cached across calls');
verify(!str_contains(json_encode($control->rows('SELECT * FROM push_tokens_cache')),'ya29'),'cached access token is sealed');
$control->query('UPDATE push_tokens_cache SET expires=?',[time()+60]);
$test();
verify(count($http->oauth)===2,'refreshed shortly before expiry');
$vault->save($pid,['service'=>'fcm','enabled'=>true,'secret'=>credential($pem)]);   // same key: cache stays valid
$test();
verify(count($http->oauth)===2,'same credential keeps the cache');
$rsa2=openssl_pkey_new(['private_key_bits'=>2048]);openssl_pkey_export($rsa2,$pem2);
$vault->save($pid,['service'=>'fcm','enabled'=>true,'secret'=>credential($pem2)]);
verify(refused($test,'fcm_auth',502),'a key the server does not know is refused (invalid_grant)');
$vault->save($pid,['service'=>'fcm','enabled'=>true,'secret'=>credential($pem)]);
$test();
// an access token revoked early: one renewal, then the call succeeds
$before=count($http->oauth);
$http->validFrom=$http->issued+2;   // the next issued token is rejected once, the one after is fine
$http->issued++;                    // current cached token (issued) no longer matches the server's idea
$http->issued--;
$http->validFrom=1;
$http->rule=null;
$control->query('UPDATE push_tokens_cache SET token=?',[$vault->seal('ya29.stale','push-token/'.$pid)]);
$r=$test();
verify($r['validated']===true && count($http->oauth)===$before+1,'401 renews the token once');
$http->rule=fn($m)=>$m['validate_only'] ?? false ? ['status'=>403,'body'=>'{"error":{"status":"PERMISSION_DENIED"}}'] : null;
verify(refused($test,'fcm_denied',502),'API not enabled reports fcm_denied');
$http->rule=fn($m)=>['status'=>400,'body'=>'{"error":{"status":"INVALID_ARGUMENT","message":"bad"}}'];
verify(refused($test,'fcm_rejected',502),'other rejection');
$http->rule=null;
foreach (['https://oauth2.googleapis.com/token','https://fcm.googleapis.com/v1/projects/x/messages:send','https://api.resend.com/emails'] as $ok) $http->check($ok);
foreach (['http://fcm.googleapis.com/v1/x','https://fcm.googleapis.com.evil.com/v1','https://evil.com/fcm.googleapis.com','https://fcm.googleapis.com@evil.com/v1','https://www.googleapis.com/x','https://googleapis.com/'] as $bad) {
    verify(refused(fn()=>$http->check($bad),'invalid_provider',503),'host '.$bad);
}
echo "ok provider\n";

// ---- sending: payload, unicode, limits ---------------------------------------------------------------------------
$ar='مرحبا بكم في التطبيق';
$http->sent=[];
$out=$send(['title'=>$ar,'body'=>$ar.' '.str_repeat('ب',100),'data'=>['screen'=>'inbox','n'=>'5','ar'=>$ar],'link'=>'https://example.com/a?b=1','ttl'=>3600,'priority'=>'high','audience'=>['type'=>'topic','topic'=>'beta']]);
$m=$out['message'];
verify($out['more']===false && $m['state']==='done' && $m['total']===3 && $m['targeted']===3 && $m['accepted']===3 && $m['failed']===0 && $m['removed']===0 && $out['processed']===3,'sent '.json_encode($m));
$first=$http->sent[0];
verify(str_contains($first['body'],$ar) && !str_contains($first['body'],'\\u06') && str_contains($first['type'],'UTF-8'),'Arabic travels as UTF-8, not \\u escapes');
$fm=$first['msg']['message'];
verify($fm['notification']==['title'=>$ar,'body'=>$ar.' '.str_repeat('ب',100)] && $fm['data']==['screen'=>'inbox','n'=>'5','ar'=>$ar,'link'=>'https://example.com/a?b=1']
    && $fm['android']==['priority'=>'HIGH','ttl'=>'3600s'] && $fm['apns']['headers']['apns-priority']==='10' && $fm['webpush']['headers']['TTL']==='3600'
    && $fm['webpush']['fcm_options']['link']==='https://example.com/a?b=1' && isset($fm['token']),'FCM v1 message shape');
verify($first['timeout']>=2 && $first['timeout']<=10,'per request timeout is bounded');
verify($control->one('SELECT title FROM push_messages')['title']===$ar,'Arabic stored');
$stored=json_encode($control->rows('SELECT * FROM push_messages'));
verify(!str_contains($stored,'ya29') && !str_contains($stored,'fcm-s1'),'no tokens or access tokens in the history');
$http->sent=[];
$send(['title'=>'t','body'=>'b','audience'=>['type'=>'account','account'=>'u1']]);
verify(!isset($http->sent[0]['msg']['message']['data']) && $http->sent[0]['msg']['message']['android']['ttl']==='86400s' && $http->sent[0]['msg']['message']['android']['priority']==='NORMAL','no data, defaults');
// byte limits are UTF-8 bytes
$ok80=str_repeat('ب',80);   // 160 bytes
$msgOf=fn(array $more)=>$more+['app'=>'demo','audience'=>['type'=>'installation','installation'=>$inst(11)],'title'=>'t','body'=>'b'];
verify(PushAdmin::message($msgOf(['title'=>$ok80]))['title']===$ok80,'title of 160 bytes (80 Arabic letters) is allowed');
verify(refused(fn()=>PushAdmin::message($msgOf(['title'=>$ok80.'ب'])),'invalid_push'),'title of 162 bytes refused although it is only 81 characters');
verify(PushAdmin::message($msgOf(['body'=>str_repeat('ب',600)]))['body']!=='','body of 1200 bytes allowed');
verify(refused(fn()=>PushAdmin::message($msgOf(['body'=>str_repeat('ب',601)])),'invalid_push'),'body of 1202 bytes refused');
foreach ([['title'=>''],['title'=>"a\nb"],['title'=>"bad\xff"],['body'=>''],['body'=>"x\0y"],['title'=>7],['ttl'=>59],['ttl'=>2419201],['ttl'=>'3600'],['priority'=>'urgent']] as $bad) {
    verify(refused(fn()=>PushAdmin::message($msgOf($bad)),'invalid_push'),'invalid '.json_encode($bad));
}
verify(PushAdmin::message($msgOf(['body'=>"line one\nline two"]))['body']==="line one\nline two",'newlines allowed in the body');
$big=array_combine(array_map(fn($i)=>'k'.$i,range(1,20)),array_fill(0,20,'v'));
verify(count(PushAdmin::message($msgOf(['data'=>$big]))['data'])===20,'20 data keys allowed');
foreach ([array_combine(array_map(fn($i)=>'k'.$i,range(1,21)),array_fill(0,21,'v')),['bad key'=>'v'],['google_x'=>'v'],['gcm.y'=>'v'],['from'=>'v'],['link'=>'v'],['notification'=>'v'],['k'=>5],['k'=>['a']],
          [str_repeat('k',41)=>'v'],['k'=>str_repeat('v',1801)],'text',['k'=>"a\xffb"]] as $bad) {
    verify(refused(fn()=>PushAdmin::message($msgOf(['data'=>$bad])),'invalid_push_data'),'data '.json_encode($bad));
}
verify(PushAdmin::message($msgOf(['data'=>(object)['k'=>'v']]))['data']==['k'=>'v'],'a JSON object arrives as stdClass and is accepted');
foreach (['javascript:alert(1)','ftp','https://exa mple.com','://x',str_repeat('a',20).'://'.str_repeat('b',400),"https://x.com/\nz"] as $bad) {
    verify(refused(fn()=>PushAdmin::message($msgOf(['link'=>$bad])),'invalid_push_link') || refused(fn()=>PushAdmin::message($msgOf(['link'=>$bad])),'invalid_push'),'link '.substr($bad,0,30));
}
verify(PushAdmin::message($msgOf(['link'=>'myapp://orders/42']))['link']==='myapp://orders/42','custom scheme deep link');
echo "ok payload and limits\n";

// ---- chunking, cursor, lease, time budget ------------------------------------------------------------------------
$control->query('DELETE FROM push_devices');$control->query('DELETE FROM push_topics');
$ins=fn(int $n,int $from)=>$control->atomic(function () use ($control,$pid,$n,$from) {
    for ($i=$from;$i<$from+$n;$i++) {
        $token='bulk-'.$i.'-'.str_repeat('z',30);
        $control->query('INSERT INTO push_devices(pid,app,installation,token_hash,token,platform,app_version,vkey,locale,subject,enabled,created,seen) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$pid,'demo',hash('sha256','i'.$i),hash('sha256',$token),$token,'android','1.0.0','000001.000000.000000.000000','ar',null,1,time(),time()]);
    }
});
$ins(450,1);
$control->query("DELETE FROM usage_daily WHERE metric='push'");
$http->sent=[];
$out=$send(['title'=>'Big','body'=>'Send','audience'=>['type'=>'all']]);
$id=$out['message']['id'];
verify($out['more']===true && $out['processed']===200 && $out['message']['state']==='sending' && $out['message']['total']===450 && $out['message']['targeted']===200,'first chunk 200 '.json_encode($out));
$vAfter=v($projects);
$cont=function (array $more=[]) use ($projects,&$id) { return $projects->handle('push-send',['project'=>'shop','env'=>'prod','version'=>v($projects),'message'=>$id,'continue'=>true]+$more); };
$out=$cont();
verify($out['processed']===200 && $out['more']===true && v($projects)===$vAfter,'second chunk, version not bumped by a continue');
verify(refused(fn()=>$projects->handle('push-send',['project'=>'shop','env'=>'prod','version'=>$vAfter-1,'message'=>$id,'continue'=>true]),'stale',409),'continue needs the current version');
$out=$cont();
$m=$out['message'];
verify($out['more']===false && $out['processed']===50 && $m['state']==='done' && $m['targeted']===450 && $m['accepted']===450 && $m['finished']!==null,'third chunk completes '.json_encode($m));
verify(count($http->sent)===450 && count(array_unique(array_column(array_column(array_column($http->sent,'msg'),'message'),'token')))===450,'every device exactly once');
verify(refused($cont,'push_finished',409),'a finished message cannot continue');
verify(refused(fn()=>$projects->handle('push-send',base($projects)+['message'=>'zz','continue'=>true]),'push_not_found',404),'unknown message');
verify(refused(fn()=>$projects->handle('push-send',base($projects)+['message'=>$id]),'invalid_input'),'message without continue or cancel');
$usage=$control->one("SELECT count,units_in,units_out,failures FROM usage_daily WHERE metric='push'");
verify($usage['count']===1 && $usage['units_in']===450 && $usage['units_out']===450,'metered '.json_encode($usage));
// lease: a second call while one is running
$out=$send(['title'=>'Lease','body'=>'x','audience'=>['type'=>'all']]);
$id=$out['message']['id'];
$control->query('UPDATE push_messages SET lease=? WHERE id=?',[time()+30,$id]);
verify(refused($cont,'in_progress',409),'a running chunk blocks a second one');
$control->query('UPDATE push_messages SET lease=? WHERE id=?',[time()-1,$id]);
verify($cont()['processed']===200,'an expired lease can be taken over (the first call died)');
// cancel
$out=$projects->handle('push-send',base($projects)+['message'=>$id,'cancel'=>true]);
verify($out['message']['state']==='cancelled' && $out['more']===false && refused($cont,'push_finished',409),'cancel stops the send');
// time budget: every round of 50 costs 7 s of the fake clock, so only three rounds fit in 18 s
$out=$send(['title'=>'Slow','body'=>'x','audience'=>['type'=>'all']]);
$id=$out['message']['id'];
$control->query('DELETE FROM push_messages WHERE id<>?',[$id]);
$control->query("UPDATE push_messages SET state='sending',resume_id=0,targeted=0,accepted=0,failed=0,removed=0,lease=0,finished=NULL WHERE id=?",[$id]);
$t=1000.0;$http->each=function () use (&$t) { $t+=7; };
$http->sent=[];
$out=$admin()->handle('push-send',['message'=>$id,'continue'=>true,'version'=>v($projects)]);
verify($out['processed']===150 && $out['more']===true && $out['message']['targeted']===150 && (int)$t-1000===21,'the call stops starting batches after the budget '.json_encode([$out['processed'],$t]));
$http->each=function () {};
$t=1000.0;
$out=$admin()->handle('push-send',['message'=>$id,'continue'=>true,'version'=>v($projects)]);
verify($out['processed']===200 && $out['more']===true,'resumes at the cursor');
$out=$admin()->handle('push-send',['message'=>$id,'continue'=>true,'version'=>v($projects)]);
verify($out['more']===false && $out['message']['targeted']===450,'and finishes');
echo "ok chunking\n";

// ---- FCM answers: invalid tokens, retries ------------------------------------------------------------------------
$control->query('DELETE FROM push_devices');
$ins(10,1000);
$dead=['bulk-1001-'=>1,'bulk-1002-'=>1];
$http->rule=function ($m) use ($dead) {
    foreach ($dead as $prefix=>$_) if (str_starts_with($m['message']['token'],$prefix)) return ['status'=>404,'body'=>'{"error":{"code":404,"status":"NOT_FOUND","details":[{"@type":"type.googleapis.com/google.firebase.fcm.v1.FcmError","errorCode":"UNREGISTERED"}]}}'];
    if (str_starts_with($m['message']['token'],'bulk-1003-')) return ['status'=>400,'body'=>'{"error":{"code":400,"status":"INVALID_ARGUMENT","message":"The registration token is not a valid FCM registration token","details":[{"@type":"type.googleapis.com/google.rpc.BadRequest","fieldViolations":[{"field":"message.token","description":"x"}]}]}}'];
    if (str_starts_with($m['message']['token'],'bulk-1004-')) return ['status'=>403,'body'=>'{"error":{"status":"PERMISSION_DENIED","details":[{"errorCode":"SENDER_ID_MISMATCH"}]}}'];
    if (str_starts_with($m['message']['token'],'bulk-1005-')) return ['status'=>400,'body'=>'{"error":{"status":"INVALID_ARGUMENT","message":"Invalid value at message.data"}}'];
    return null;
};
$out=$send(['title'=>'Clean','body'=>'x','audience'=>['type'=>'all']]);
$m=$out['message'];
// the payload-style INVALID_ARGUMENT on 1005 aborts the send after its batch
verify($m['state']==='failed' && $m['error']==='fcm_rejected' && $m['removed']===4 && $m['accepted']===5 && $m['failed']===1 && $m['targeted']===10,'tokens removed, payload error stops the send '.json_encode($m));
verify($control->one('SELECT count(*) n FROM push_devices')['n']===6,'invalid tokens deleted, a payload complaint deletes nothing');
verify(!str_contains(json_encode($m),'registration token'),'provider text is not stored');
$http->rule=null;
// retries on 503 and 429, honouring Retry-After
$control->query('DELETE FROM push_devices');$ins(4,2000);
$calls=[];
$http->rule=function ($m) use (&$calls) {
    $tk=$m['message']['token'];
    $calls[$tk]=($calls[$tk] ?? 0)+1;
    if (str_starts_with($tk,'bulk-2000-') && $calls[$tk]<=2) return ['status'=>503,'body'=>'{"error":{"status":"UNAVAILABLE"}}'];
    if (str_starts_with($tk,'bulk-2001-') && $calls[$tk]===1) return ['status'=>429,'body'=>'{"error":{"status":"QUOTA_EXCEEDED"}}','retry_after'=>3];
    if (str_starts_with($tk,'bulk-2002-')) return ['status'=>500,'body'=>'oops'];
    if (str_starts_with($tk,'bulk-2003-') && $calls[$tk]===1) return ['status'=>0,'body'=>''];
    return null;
};
$sleeps=[];
$sendT=fn(array $more)=>$admin()->handle('push-send',$more);
$out=$admin()->handle('push-send',base($projects)+['app'=>'demo','audience'=>['type'=>'all'],'title'=>'Retry','body'=>'x']);
$m=$out['message'];
verify($m['state']==='done' && $m['accepted']===3 && $m['failed']===1 && $m['removed']===0,'transient errors retried, a persistent 500 fails after bounded retries '.json_encode($m));
verify($calls['bulk-2000-'.str_repeat('z',30)]===3 && $calls['bulk-2002-'.str_repeat('z',30)]===PushAdmin::RETRIES+1 && $calls['bulk-2003-'.str_repeat('z',30)]===2,'attempt counts '.json_encode(array_values($calls)));
verify(count($sleeps)>=1 && max($sleeps)<=8 && in_array(3.0,$sleeps,true),'Retry-After honoured and bounded '.json_encode($sleeps));
// a Retry-After that does not fit before the deadline is not waited for
$control->query('DELETE FROM push_devices');$ins(1,3000);
$sleeps=[];$t=1000.0;
$http->rule=fn()=>['status'=>429,'body'=>'{}','retry_after'=>3600];
$http->each=function () use (&$t) { $t+=20; };
$out=$admin()->handle('push-send',base($projects)+['app'=>'demo','audience'=>['type'=>'all'],'title'=>'Late','body'=>'x']);
verify($out['message']['failed']===1 && $sleeps===[],'no sleeping past the deadline '.json_encode($sleeps));
$http->each=function () {};$http->rule=null;
// access token expired mid-send: renewed once
$control->query('DELETE FROM push_devices');$ins(3,4000);
$control->query('UPDATE push_tokens_cache SET token=?,expires=?',[$vault->seal('ya29.old','push-token/'.$pid),time()+3000]);
$n=count($http->oauth);
$out=$admin()->handle('push-send',base($projects)+['app'=>'demo','audience'=>['type'=>'all'],'title'=>'Renew','body'=>'x']);
verify($out['message']['accepted']===3 && count($http->oauth)===$n+1,'a rejected access token is renewed and the batch retried');
$http->validFrom=PHP_INT_MAX;   // the server never accepts any token
$out=$admin()->handle('push-send',base($projects)+['app'=>'demo','audience'=>['type'=>'all'],'title'=>'Auth','body'=>'x']);
verify($out['message']['state']==='failed' && $out['message']['error']==='fcm_auth' && $out['message']['accepted']===0,'persistent 401 ends as fcm_auth');
$http->validFrom=1;
$http->rule=fn()=>['status'=>403,'body'=>'{"error":{"status":"PERMISSION_DENIED"}}'];
$out=$admin()->handle('push-send',base($projects)+['app'=>'demo','audience'=>['type'=>'all'],'title'=>'Deny','body'=>'x']);
verify($out['message']['error']==='fcm_denied','403 without a sender mismatch stops as fcm_denied');
$http->rule=null;
echo "ok fcm answers\n";

// ---- limits, idempotent replay, versions, purge, history ---------------------------------------------------------
$control->query("DELETE FROM usage_daily WHERE metric='push'");
$control->query('DELETE FROM push_devices');$ins(5,5000);
$day=gmdate('Y-m-d');
$control->query("INSERT INTO usage_daily(pid,app,day,metric,count,units_in,units_out,cost,failures) VALUES(?,?,?,'push',?,0,0,0,0)",[$pid,'demo',$day,PushAdmin::SENDS_PER_DAY]);
$try=fn()=>$projects->handle('push-send',base($projects)+['app'=>'demo','audience'=>['type'=>'all'],'title'=>'Cap','body'=>'x']);
try { $try(); verify(false,'cap'); } catch (Fault $e) { verify($e->getMessage()==='daily_limit' && $e->getCode()===429 && $e->details['retry_after']>0,'sends per day'); }
$control->query("UPDATE usage_daily SET count=1,units_in=? WHERE metric='push'",[PushAdmin::RECIPIENTS_PER_DAY-3]);
verify(refused($try,'daily_limit',429),'recipients per day (5 more would pass 20000)');
$control->query("UPDATE usage_daily SET count=0,units_in=0 WHERE metric='push'");
verify(refused(fn()=>$projects->handle('push-send',['version'=>1]+base($projects)+['app'=>'demo','audience'=>['type'=>'all'],'title'=>'Old','body'=>'x']),'stale',409),'a stale version is refused');
verify(refused(fn()=>$projects->handle('push-send',base($projects)+['app'=>'demo','audience'=>['type'=>'topic','topic'=>'nobody'],'title'=>'None','body'=>'x']),'empty_audience'),'empty audience');
$control->query('DELETE FROM push_devices');$ins(PushAdmin::MAX_AUDIENCE+1,10000);
verify(refused($try,'audience_too_large'),'audience over the cap');
$dryBig=$projects->handle('push-send',['project'=>'shop','env'=>'prod','app'=>'demo','audience'=>['type'=>'all'],'dry_run'=>true]);
verify($dryBig['audience']===PushAdmin::MAX_AUDIENCE+1 && $dryBig['allowed']===false && $dryBig['limits']['max_audience']===5000,'dry run reports the cap');
verify(refused(fn()=>reg($push,500,tok('late')),'device_limit',409),'per app device cap');
$control->query('DELETE FROM push_devices');$ins(5,5000);
// Idempotent replay: the gateway wraps the same call in Idempotency::run
$calls=count($http->sent);
$input=base($projects)+['app'=>'demo','audience'=>['type'=>'all'],'title'=>'Once','body'=>'x'];
[$first,$replay]=Idempotency::run($control,'owner/x/push-send','abcdefgh1','owner/push-send',$input,fn()=>$projects->handle('push-send',$input));
[$again,$replay2]=Idempotency::run($control,'owner/x/push-send','abcdefgh1','owner/push-send',$input,fn()=>$projects->handle('push-send',$input));
verify($replay===false && $replay2===true && $again['message']['id']===$first['message']['id'] && count($http->sent)===$calls+5,'a replayed send reaches FCM once');
verify(refused(fn()=>Idempotency::run($control,'owner/x/push-send','abcdefgh1','owner/push-send',['title'=>'Other']+$input,fn()=>[]),'idempotency_mismatch',409),'same key, other message');
// audit and version
$audit=array_column($control->rows('SELECT action FROM audit WHERE pid=?',[$pid]),'action');
verify(in_array('push-send',$audit,true) && in_array('push-continue',$audit,true) && in_array('push-cancel',$audit,true),'audit rows '.json_encode(array_count_values($audit)));
verify(!str_contains(json_encode($control->rows('SELECT * FROM audit')),'Once'),'audit rows carry no message text');
// history and devices views
$list=$projects->handle('push-list',['project'=>'shop','env'=>'prod','limit'=>3]);
verify(count($list['messages'])===3 && $list['more']===true && $list['messages'][0]['created']>=$list['messages'][1]['created'] && $list['next_before']!==null,'history pages');
verify(!str_contains(json_encode($list),'bulk-'),'history has no tokens');
verify(refused(fn()=>$projects->handle('push-list',['project'=>'shop','env'=>'prod','limit'=>500]),'invalid_limit'),'history limit');
$control->query('DELETE FROM push_devices');$control->query('DELETE FROM push_topics');
foreach ($seed as [$i,$plat,$ver,$acct,$topics]) reg($push,$i,tok('s'.$i),['platform'=>$plat,'app_version'=>$ver,'topics'=>$topics],$acct);
$d=$projects->handle('push-devices',['project'=>'shop','env'=>'prod','app'=>'demo']);
verify($d['total']===6 && $d['enabled']===6 && $d['installations']===6 && (array)$d['platforms']==['android'=>2,'ios'=>2,'macos'=>1,'web'=>1] && $d['topics'][0]==['topic'=>'news','count'=>3] && count($d['devices'])===6,'device counts '.json_encode([$d['total'],$d['platforms'],$d['topics']]));
verify(!str_contains(json_encode($d),tok('s11')) && strlen($d['devices'][0]['token_tail'])===6,'only the last 6 characters of a token are shown');
foreach ([['u2',1],[substr($inst(12),0,8),1],['2.0.0',1],['beta',2],['news',3],['zzz',0]] as [$q,$n]) {
    verify(count($projects->handle('push-devices',['project'=>'shop','env'=>'prod','app'=>'demo','search'=>$q])['devices'])===$n,'search '.$q);
}
verify(count($projects->handle('push-devices',['project'=>'shop','env'=>'prod','app'=>'demo','platform'=>'ios'])['devices'])===2,'platform filter');
$pg=$projects->handle('push-devices',['project'=>'shop','env'=>'prod','app'=>'demo','limit'=>4]);
verify(count($pg['devices'])===4 && $pg['more']===true && count($projects->handle('push-devices',['project'=>'shop','env'=>'prod','app'=>'demo','limit'=>4,'offset'=>4])['devices'])===2,'device paging');
// purge
$control->query('UPDATE push_devices SET seen=? WHERE installation=?',[time()-300*86400,$inst(11)]);
$pur=fn(array $more)=>$projects->handle('push-purge',base($projects)+['app'=>'demo']+$more);
verify($pur(['what'=>'stale'])['removed']===1 && devices($control,$pid)===5,'purge stale (default 270 days)');
verify(refused(fn()=>$pur(['what'=>'stale','days'=>5]),'invalid_input'),'days floor');
verify(refused(fn()=>$pur(['what'=>'everything']),'invalid_input'),'what');
$push()->handle('preferences',['enabled'=>false],key64(16),null);
verify($pur(['what'=>'opted_out'])['removed']===1,'purge opted out');
verify($control->one("SELECT count(*) n FROM push_topics WHERE installation=?",[$inst(11)])['n']===0,'topics of purged installations removed');
verify($pur(['what'=>'history','days'=>7])['removed']===0,'history purge keeps recent messages');
$control->query('UPDATE push_messages SET created=created-?',[100*86400]);
verify($pur(['what'=>'history'])['removed']>=1,'history older than 90 days purged');
verify($pur(['what'=>'all'])['removed']===4 && devices($control,$pid)===0 && $control->one('SELECT count(*) n FROM push_topics')['n']===0,'purge all');
verify(in_array('push-purge',array_column($control->rows('SELECT action FROM audit'),'action'),true),'purge audited');
// paused environment and wrong app
$p=$projects->find('shop','prod');
$projects->handle('settings',['project'=>'shop','env'=>'prod','version'=>$p['version'],'name'=>'Shop','enabled'=>false,'quota'=>5,'services'=>['config']]);
$paused=$projects->find('shop','prod');
verify(refused(fn()=>$projects->authorize($paused,$publicKey,'push','push.register',$demo),'disabled',403),'a paused environment refuses registration');
echo "ok limits, replay, views, purge\n";

array_map('unlink',array_filter(glob($root.'*'),'is_file'));
@rmdir($root);
echo "PASS push: scopes, register, cap, move, topics, opt-out, audiences, JWT and OAuth cache, unicode, byte limits, chunking, cursor, lease, time budget, invalid tokens, retries, limits, replay, purge\n";
