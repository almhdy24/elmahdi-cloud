<?php
declare(strict_types=1);
// D1, D2: limits sized for an app with about 20,000 installs. The daily allowance may go up to 1,000,000 a day, and the per-app
// per-minute budget grows with it (10 times the average rate, at least the old 1,200, at most 20,000), so a release-day peak
// is not refused. Defaults for new apps stay small.
use App\Cloud\{Control,Fault,Projects};
use App\Controllers\Gateway;
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function refused(callable $f):bool { try { $f(); return false; } catch (Fault $e) { return true; } }
$root=sys_get_temp_dir().'/scale'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
try {
    $control=Control::init($root.'control');
    $projects=new Projects($control,$root);
    $projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
    $v=fn()=>['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version']];
    $app=fn(int $daily,string $slug='big')=>$projects->handle('application',$v()+['app'=>$slug,'edit'=>false,'name'=>'Big','platform'=>'android','client'=>'com.example.'.$slug,'origin'=>'','enabled'=>true,
        'scopes'=>['config.read'],'daily'=>$daily,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false]);
    $app(1000000);
    $pid=$projects->find('shop','prod')['id'];
    verify($projects->platform()->app($pid,'big')['daily']===1000000,'an app may get 1,000,000 requests a day');
    verify(refused(fn()=>$app(1000001,'bigger')),'more than 1,000,000 is refused');
    verify(Gateway::appMinute(['daily'=>1000])===1200 && Gateway::appMinute(['daily'=>100000])===1200,'small and medium apps keep 1,200 a minute');
    verify(Gateway::appMinute(['daily'=>300000])===2083 && Gateway::appMinute(['daily'=>1000000])===6944,'large apps get 10 times their average rate');
    verify(Gateway::appMinute(['daily'=>100000000])===20000,'capped at 20,000 a minute');
    verify(substr_count(file_get_contents(__DIR__.'/../api.almhdy24.com/app/Controllers/Gateway.php'),'\'app\',$p[\'id\'].\'/\'.$slug,1200)')===0,'no fixed 1,200 app budget left in the gateway');
    echo "PASS scale limits: 1,000,000 a day per app, per-minute budget scales with it, small apps unchanged\n";
} finally {
    foreach (glob($root.'*') as $f) unlink($f);
    rmdir($root);
}
