<?php
declare(strict_types=1);
// Owner provider tests: a real round trip per provider (here against a fake HTTP layer, nothing leaves the machine).
// Resend sends one test email; R2 writes, reads back and deletes a test file; OpenAI/Gemini answer one short prompt.
use App\Cloud\{Control,Fault,Projects,ProviderHttp};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function code(callable $f):string { try { $f(); return 'ok'; } catch (Fault $e) { return $e->getMessage(); } }
final class FakeHttp extends ProviderHttp {
    public array $calls=[];public array $objects=[];public bool $corrupt=false;public bool $down=false;
    public function send(string $url,string $method,string $body,array $headers=[],?string $aws=null): string {
        $this->calls[]=[$method,$url];
        if ($this->down) throw new Fault('provider_unavailable',502,['provider_status'=>403]);
        if ($method==='PUT') { $this->objects[$url]=$body; return ''; }
        if ($method==='GET') return $this->corrupt ? 'something else' : ($this->objects[$url] ?? '');
        if ($method==='DELETE') { unset($this->objects[$url]); return ''; }
        return '';
    }
    public function json(string $url,string $key,array $body,array $extra=[]): array {
        $this->calls[]=['POST',$url,$body];
        if ($this->down) throw new Fault('provider_unavailable',502,['provider_status'=>401]);
        if (str_contains($url,'resend')) return ['id'=>'msg_123'];
        return ['choices'=>[['message'=>['content'=>' OK ']]],'usage'=>['prompt_tokens'=>9,'completion_tokens'=>1]];
    }
}
$root=sys_get_temp_dir().'/ptest'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
try {
    $control=Control::init($root.'control');
    $http=new FakeHttp();
    $projects=new Projects($control,$root,str_repeat('s',64),$http);
    $projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
    $v=fn()=>['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version']];
    $test=fn(array $in)=>$projects->handle('provider-test',['project'=>'shop','env'=>'prod']+$in);
    $c=code(fn()=>$test(['service'=>'r2']));verify($c==='connector_disabled','an unconfigured provider says so: '.$c);
    verify(code(fn()=>$test(['service'=>'fcm']))==='invalid_input','fcm keeps its own push test');
    $projects->handle('connector',$v()+['service'=>'resend','enabled'=>true,'secret'=>'re_testkey123','from'=>'app@example.com']);
    $projects->handle('connector',$v()+['service'=>'r2','enabled'=>true,'account'=>str_repeat('a',32),'bucket'=>'my-bucket','access'=>'AKIA12345678','secret'=>'s3cr3t-r2-secret-value']);
    $projects->handle('connector',$v()+['service'=>'gemini','enabled'=>true,'secret'=>'AIzaTEST-gemini-key-0001']);
    // Resend: needs a valid address, sends one email and returns the provider id.
    verify(code(fn()=>$test(['service'=>'resend','to'=>'nope']))==='invalid_email','address validated');
    $r=$test(['service'=>'resend','to'=>'Owner@Example.com']);
    verify($r['ok']===true && $r['message_id']==='msg_123' && $r['to']==='owner@example.com' && is_int($r['ms']),'email test '.json_encode($r));
    $mail=end($http->calls);
    verify($mail[2]['from']==='app@example.com' && $mail[2]['to']===['owner@example.com'] && str_contains($mail[2]['subject'],'test'),'sent from the configured sender');
    // R2: write, read back, delete; the object is gone afterwards.
    $http->calls=[];
    $r=$test(['service'=>'r2']);
    verify($r['ok']===true && $r['read_back']===true && $r['deleted']===true && array_column($http->calls,0)===['PUT','GET','DELETE'],'r2 round trip '.json_encode($http->calls));
    verify(str_contains($http->calls[0][1],'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.r2.cloudflarestorage.com/my-bucket/ec/_provider-test/') && $http->objects===[],'test file under ec/_provider-test/ and removed');
    $http->corrupt=true;$http->calls=[];
    verify(code(fn()=>$test(['service'=>'r2']))==='provider_response' && end($http->calls)[0]==='DELETE','a wrong read-back fails, and the file is still deleted');
    $http->corrupt=false;
    // AI: a model is needed (typed, or the first route of that provider); the reply comes back.
    verify(code(fn()=>$test(['service'=>'gemini']))==='model_required','no route and no model');
    $r=$test(['service'=>'gemini','model'=>'gemini-2.5-flash']);
    verify($r['ok']===true && $r['reply']==='OK' && $r['model']==='gemini-2.5-flash' && str_contains(end($http->calls)[1],'generativelanguage.googleapis.com'),'gemini answered '.json_encode($r));
    verify(code(fn()=>$test(['service'=>'gemini','model'=>'bad model; drop']))==='invalid_input','model name validated');
    // A provider error is reported, not swallowed; every test is audited.
    $http->down=true;
    verify(code(fn()=>$test(['service'=>'gemini','model'=>'gemini-2.5-flash']))==='provider_unavailable','provider error surfaces');
    verify((int)$control->one("SELECT count(*) n FROM audit WHERE action LIKE 'provider-test:%'")['n']===5,'every completed or failed test is audited');
    verify(str_contains(file_get_contents(__DIR__.'/../api.almhdy24.com/app/Cloud/Owner.php'),"'provider-test'"),'needs the owner password');
    echo "PASS provider tests: email send, R2 write/read/delete, AI prompt, validation, errors surface, audited, password-gated\n";
} finally {
    foreach (glob($root.'*') as $f) unlink($f);
    rmdir($root);
}
