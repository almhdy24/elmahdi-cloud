<?php
declare(strict_types=1);
// B1: crash reports must reach the console. Analytics always sends `report`, so the view runs as `analytics-report`.
use App\Cloud\{Control,Crashes,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$root=sys_get_temp_dir().'/acr'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
try {
    $control=Control::init($root.'control');
    $projects=new Projects($control,$root);
    $projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
    $p=$projects->find('shop','prod');
    $projects->handle('application',['project'=>'shop','env'=>'prod','version'=>$p['version'],'app'=>'demo','edit'=>false,'name'=>'Demo','platform'=>'android',
        'client'=>'com.example.demo','origin'=>'','enabled'=>true,'scopes'=>['config.read','crash.write'],'daily'=>100,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false]);
    (new Crashes($control))->report($projects->platform()->app($p['id'],'demo'),['message'=>'Null check failed','stack'=>"a.dart:1",'version'=>'1.6.2']);
    // The exact body pages/Analytics.vue sends.
    $day=gmdate('Y-m-d');
    $view=$projects->handle('view',['section'=>'analytics','project'=>'shop','env'=>'prod','report'=>['from'=>$day,'to'=>$day,'app'=>'','offset'=>0,'event'=>'']]);
    verify(count($view['crashes'] ?? [])===1 && $view['crashes'][0]['message']==='Null check failed','crashes are returned with a report '.json_encode(array_keys($view)));
    verify(isset($view['report']),'the report is still returned');
    $plain=$projects->handle('view',['section'=>'analytics','project'=>'shop','env'=>'prod']);
    verify(count($plain['crashes'] ?? [])===1,'and without one');
    echo "PASS analytics crashes: returned for the console's real request (with report) and without\n";
} finally {
    foreach (glob($root.'*') as $f) unlink($f);
    rmdir($root);
}
