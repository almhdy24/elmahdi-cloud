<?php
declare(strict_types=1);
use App\Cloud\{Control,Store,Fault,Platform,Connectors,ProviderHttp,TransactionalMail,EmailAdapter,ResendWebhook,Objects,Ai,Identity};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function ensure(bool $x):void { if (!$x) throw new RuntimeException('Assertion failed'); }
function denied(string $code,callable $test):void {
    try { $test(); } catch (Fault $e) { ensure($e->getMessage()===$code); return; }
    throw new RuntimeException('Expected '.$code);
}
$dir=sys_get_temp_dir().'/ec-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
$db=Control::init($dir.'/control');
$token=bin2hex(random_bytes(32));
$registry=new Platform($db,$token);
$registry->install();
$vault=new Connectors($db,$token);
$http=new class extends ProviderHttp {
    public array $calls=[],$objects=[];
    public bool $fail=false;
    public function send(string $url,string $method,string $body,array $headers=[],?string $aws=null):string {
        if ($aws) {
            if ($method==='PUT') $this->objects[$url]=$body;
            if ($method==='DELETE') { if ($this->fail) throw new Fault('provider_unavailable',502); unset($this->objects[$url]); }
            return $this->objects[$url]??'';
        }
        if (str_ends_with($url,'/emails')) {
            $this->calls[]=end($headers);
            if (count($this->calls)===1) throw new Fault('provider_transient',502);
            return json_encode(['id'=>'msg-'.count($this->calls)]);
        }
        return '{"choices":[{"message":{"content":"ok"}}],"usage":{"prompt_tokens":5,"completion_tokens":2}}';
    }
};
$smtp=new class implements EmailAdapter {
    public string $text='';
    public function deliver(string $from,string $to,string $subject,string $text,string $request):string {
        ensure($from==='owner@example.invalid');
        $this->text=$text;
        return 'staged-'.bin2hex(random_bytes(6));
    }
};
$mail=new TransactionalMail($db,$vault,$http,$token,$smtp);
foreach (['dev','prod'] as $pid) {
    $db->query("INSERT INTO projects(id,project,env,name) VALUES(?,'sandbox',?,'Example')",[$pid,$pid]);
    $registry->saveApp($pid,'ios',['name'=>'Example','platform'=>'ios','client'=>'example.app','enabled'=>true,
        'daily'=>20,'storage_mb'=>1,'ai_daily'=>1,'ai_budget'=>50000,'mail_daily'=>5,'scopes'=>['auth.start']]);
}
$app=$registry->app('dev','ios');
$secret=bin2hex(random_bytes(20));
$sign=random_bytes(32);
foreach (['resend','resend-webhook','r2','gemini','openai'] as $service) {
    $vault->save('dev',['service'=>$service,'enabled'=>true,'secret'=>$service==='resend-webhook'?'whsec_'.base64_encode($sign):$secret,
        'account'=>str_repeat('a',32),'access'=>'staging_only','bucket'=>'bucket','from'=>'sender@example.invalid']);
}
denied('connector_disabled',fn()=>$vault->read('prod','resend'));
ensure(!str_contains(json_encode($registry->view('dev','providers')),$secret));
$settings=['provider'=>'resend','per_minute'=>5,'retries'=>1,'sender'=>'owner@example.invalid','templates'=>TransactionalMail::TEMPLATES];
TransactionalMail::save($db,'dev','ios',$settings);
$payload=['request_id'=>'test-request-123','subject'=>'Note','text'=>'not in logs','to'=>'test@example.invalid'];
ensure($mail->send($app,$payload)['id']==='msg-2');
$mail->send($app,$payload);
ensure(count($http->calls)===2 && $http->calls[0]===$http->calls[1]);
$webhook=new ResendWebhook($db,$vault);
$body=json_encode(['type'=>'email.bounced','data'=>['email_id'=>'msg-2','bounce'=>['type'=>'Permanent']]]);
$time=(string)time();
$signature='v1,'.base64_encode(hash_hmac('sha256','evt.'.$time.'.'.$body,$sign,true));
denied('invalid_webhook',fn()=>$webhook->receive('dev',$body.' ','evt',$time,$signature));
denied('invalid_webhook',fn()=>$webhook->receive('dev',$body,'evt',(string)(time()-350),$signature));
for ($i=0;$i<2;$i++) $webhook->receive('dev',$body,'evt',$time,$signature);
ensure($db->one('SELECT count(*) n FROM email_events')['n']===1);
denied('recipient_suppressed',fn()=>$mail->send($app,['request_id'=>'new-request-123']+$payload));
$settings['templates']['verify']['text']='Verify {{code}}';
TransactionalMail::save($db,'dev','ios',['provider'=>'smtp','retries'=>0]+$settings);
$auth=Store::init($dir.'/auth','project');
$email=['email'=>'auth@example.invalid'];
Identity::handle($auth,'register',$email+['password'=>bin2hex(random_bytes(12))],'');
Identity::handle($auth,'request-verification',$email,'',fn($to,$purpose,$code)=>$mail->send($app,compact('to','code')+['request_id'=>'verify-request-123'],$purpose));
ensure(str_starts_with($smtp->text,'Verify '));
$code=substr($smtp->text,7);
Identity::handle($auth,'verify',['code'=>$code],'');
denied('invalid_code',fn()=>Identity::handle($auth,'verify',['code'=>$code],''));
$logs=json_encode($db->rows('SELECT * FROM email_log'));
foreach ([$code,'example.invalid','not in logs'] as $v) ensure(!str_contains($logs,$v));
denied('daily_limit',fn()=>$mail->send(['mail_daily'=>2]+$app,['request_id'=>'limit-test-1234','to'=>'next@example.invalid']+$payload));
TransactionalMail::save($db,'dev','ios',['per_minute'=>1]+$settings);
denied('too_many',fn()=>$mail->send($app,['request_id'=>'rate-test-12345','to'=>'next@example.invalid']+$payload));
$r2=new Objects($db,$vault,$http);
$id=$r2->put($app,'person','hello.txt','Hello world')['id'];
denied('not_found',fn()=>$r2->handle($app,'other',['op'=>'download','id'=>$id]));
denied('not_found',fn()=>$r2->handle($registry->app('prod','ios'),'server',['op'=>'download','id'=>$id]));
ensure($r2->handle($app,'person',['op'=>'download','id'=>$id])['body']==='Hello world');
denied('quota',fn()=>$r2->put(['storage_mb'=>0]+$app,'person','test.txt','Hello'));
$r2->handle($app,'person',['op'=>'delete','id'=>$id]);
ensure(!$http->objects);
// Account deletion removes the person's R2 objects. A failing R2 keeps the keys queued, never dropped.
$mine=[$r2->put($app,'leaving','a.txt','aaa')['id'],$r2->put($app,'leaving','b.txt','bbb')['id']];
$keep=$r2->put($app,'staying','c.txt','ccc')['id'];
$http->fail=true;
$r2->purgeSubject($app,'leaving');
ensure(count($http->objects)===3);
ensure($db->one("SELECT count(*) n FROM remote_cleanup")['n']===2);
ensure($db->one("SELECT count(*) n FROM remote_files WHERE state='deleting' AND subject=''")['n']===2);
$r2->sweep('dev');   // still backing off
ensure(count($http->objects)===3 && $db->one("SELECT min(tries) n FROM remote_cleanup")['n']>=1);
$http->fail=false;
$r2->sweep('dev');
ensure(count($http->objects)===3);
$db->query('UPDATE remote_cleanup SET next_at=0');
$r2->sweep('dev');
ensure(count($http->objects)===1 && $db->one("SELECT count(*) n FROM remote_cleanup")['n']===0);
ensure($r2->handle($app,'staying',['op'=>'download','id'=>$keep])['body']==='ccc');
$r2->handle($app,'staying',['op'=>'delete','id'=>$keep]);
Ai::save($db,'dev','ios',['provider'=>'gemini','model'=>'mock','alias'=>'test','price_in'=>100,'price_out'=>200,'max_output'=>100,'enabled'=>true]);
$ai=new Ai($db,$vault,$http);
$input=['prompt'=>'Hello','route'=>'test'];
ensure($ai->generate($app,$input)['estimated_micro_usd']===9);
denied('daily_limit',fn()=>$ai->generate($app,$input));
echo "PASS isolated provider fixtures, retries, SMTP dispatch, OTP redaction, webhook replay, suppression, quotas, R2 isolation, AI estimates\n";
} finally {
    foreach (glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
}
