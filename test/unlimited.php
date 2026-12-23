<?php
declare(strict_types=1);
// "Unlimited" daily requests: an app's daily = 0 means no daily cap for ordinary and core requests. The per-minute budget
// (at its 20,000 maximum), the per-address limits and the sync, AI and mail caps still apply.
use App\Cloud\{Control,Fault,Meter,Projects};
use App\Controllers\Gateway;
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function code(callable $f):string { try { $f(); return 'ok'; } catch (Fault $e) { return $e->getMessage(); } }
$root=sys_get_temp_dir().'/unl'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
try {
    $control=Control::init($root.'control');
    $projects=new Projects($control,$root);
    $projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
    $v=fn()=>['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version']];
    $projects->handle('application',$v()+['app'=>'big','edit'=>false,'name'=>'Big','platform'=>'android','client'=>'com.x.big','origin'=>'','enabled'=>true,
        'scopes'=>['config.read'],'daily'=>0,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false]);
    $pid=$projects->find('shop','prod')['id'];$app=$projects->platform()->app($pid,'big');
    verify($app['daily']===0,'0 is accepted as unlimited');
    verify(Gateway::dailyLimit($app)===PHP_INT_MAX && Gateway::dailyLimit(['daily'=>1000])===1000,'0 means no daily cap; other values unchanged');
    verify(Gateway::appMinute($app)===20000 && Gateway::appMinute(['daily'=>1000])===1200,'the per-minute safety budget stays, at its maximum');
    $control->query("INSERT INTO usage_daily VALUES(?,?,?,'requests',5000000,0,0,0,0)",[$pid,'big',gmdate('Y-m-d')]);
    $control->query("INSERT INTO usage_daily VALUES(?,?,?,'requests.core',5000000,0,0,0,0)",[$pid,'big',gmdate('Y-m-d')]);
    $meter=new Meter($control,$app);
    verify(code(fn()=>$meter->reserve('requests',Gateway::dailyLimit($app)))==='ok' && code(fn()=>$meter->reserveCore(Gateway::dailyLimit($app)))==='ok','5,000,000 requests a day and still served');
    verify(code(fn()=>$meter->reserve('ai',$app['ai_daily']))==='daily_limit','other caps are untouched: ai_daily 0 still means AI is off');
    $src=file_get_contents(__DIR__.'/../api.almhdy24.com/app/Controllers/Gateway.php');
    verify(!preg_match("/reserve(Core)?\\((?:'requests',)?\\\$app\\['daily'\\]\\)/",$src),'every request reservation goes through dailyLimit()');
    echo "PASS unlimited: daily 0 = no daily cap, per-minute budget kept, other caps unchanged\n";
} finally {
    foreach (glob($root.'*') as $f) unlink($f);
    rmdir($root);
}
