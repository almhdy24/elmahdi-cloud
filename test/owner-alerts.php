<?php
declare(strict_types=1);
// Feature 2: the owner gets an email when an app starts refusing requests: on the first daily_limit of the day, and when
// too_many from one address reaches 500 in a day. At most once per app, code and day; a failing send never breaks a request.
use App\Cloud\{Control,EmailAdapter,Fault,Meter,OwnerAlerts,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function code(callable $f):string { try { $f(); return 'ok'; } catch (Fault $e) { return $e->getMessage(); } }
$root=sys_get_temp_dir().'/oal'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
try {
    $control=Control::init($root.'control');
    $projects=new Projects($control,$root,str_repeat('s',64));
    $projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
    $v=fn()=>['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version']];
    foreach (['books','notes'] as $slug) $projects->handle('application',$v()+['app'=>$slug,'edit'=>false,'name'=>ucfirst($slug),'platform'=>'android','client'=>'com.x.'.$slug,'origin'=>'','enabled'=>true,
        'scopes'=>['config.read'],'daily'=>100,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false]);
    $p=$projects->find('shop','prod');$books=$projects->platform()->app($p['id'],'books');$notes=$projects->platform()->app($p['id'],'notes');
    $sent=[];
    $fake=new class($sent) implements EmailAdapter { public bool $fail=false; public function __construct(public array &$sent) {}
        public function deliver(string $from,string $to,string $subject,string $text,string $request): string { if ($this->fail) throw new RuntimeException('smtp down'); $this->sent[]=compact('from','to','subject','text'); return 'id'; } };
    OwnerAlerts::$adapter=$fake;OwnerAlerts::$from='alerts@example.com';
    $alerts=fn()=>new OwnerAlerts($control,str_repeat('s',64));
    $alerts()->refused($books,'daily_limit');
    verify($sent===[],'no address set: nothing is sent');
    verify(code(fn()=>$projects->handle('alert-settings',$v()+['email'=>'not an email']))==='invalid_email','address validated');
    $projects->handle('alert-settings',$v()+['email'=>'owner@example.com']);
    verify($projects->handle('view',['project'=>'shop','env'=>'prod','section'=>'settings'])['alerts']['email']==='owner@example.com','the setting is shown');
    $alerts()->refused($books,'daily_limit');
    $alerts()->refused($books,'daily_limit');
    verify(count($sent)===1 && $sent[0]['to']==='owner@example.com' && str_contains($sent[0]['subject'],'Books') && str_contains($sent[0]['text'],'daily limit'),'one email for the first daily_limit of the day '.json_encode($sent));
    verify(str_contains($sent[0]['text'],'02:00') && str_contains($sent[0]['text'],'Khartoum'),'the email says when the limit resets, in Khartoum time');
    $alerts()->refused($notes,'daily_limit');
    verify(count($sent)===2,'another app has its own alert');
    // too_many: only once the day's count reaches 500.
    $meter=new Meter($control,$books);
    for ($i=0;$i<499;$i++) $meter->refused('too_many');
    $alerts()->refused($books,'too_many');
    verify(count($sent)===2,'499 too_many: no email');
    $meter->refused('too_many');
    $alerts()->refused($books,'too_many');$alerts()->refused($books,'too_many');
    verify(count($sent)===3 && str_contains($sent[2]['text'],'500'),'500 too_many: one email');
    // A failing transport never breaks the caller.
    $fake->fail=true;
    $control->query("DELETE FROM owner_alerts WHERE name LIKE 'sent:%'");
    verify(code(fn()=>$alerts()->refused($books,'daily_limit'))==='ok','a failing send is swallowed');
    // Clearing the address turns alerts off.
    $fake->fail=false;$control->query("DELETE FROM owner_alerts WHERE name LIKE 'sent:%'");
    $projects->handle('alert-settings',$v()+['email'=>'']);
    $alerts()->refused($books,'daily_limit');
    verify(count($sent)===3,'an empty address turns alerts off');
    echo "PASS owner alerts: daily_limit once a day per app, too_many at 500, reset time in Khartoum time, failures swallowed\n";
} finally {
    foreach (glob($root.'*') as $f) unlink($f);
    rmdir($root);
}
