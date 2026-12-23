<?php
declare(strict_types=1);
// B5: /health stays a cheap liveness answer; /health/ready opens the console database and checks the data folder, is cached
// for a few seconds, answers 503 on failure and never gives details. Through the real gateway under `php -S`.
use App\Cloud\{Control,Passwords,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$api=realpath(__DIR__.'/../api.almhdy24.com');
$tmp=sys_get_temp_dir().'/hr'.bin2hex(random_bytes(4));
$tree=$tmp.'/api';
$copy=function (string $from,string $to) use (&$copy) {
    mkdir($to,0700,true);
    foreach (scandir($from) as $f) {
        if ($f==='.' || $f==='..' || in_array($f,['vendor','writable','.git'],true)) continue;
        is_dir("$from/$f") ? $copy("$from/$f","$to/$f") : copy("$from/$f","$to/$f");
    }
};
$copy($api,$tree);
symlink($api.'/vendor',$tree.'/vendor');
foreach (['cache','logs','session','uploads','cloud'] as $d) mkdir("$tree/writable/$d",0700,true);
$sock=stream_socket_server('tcp://127.0.0.1:0');
$port=(int)explode(':',stream_socket_get_name($sock,false))[1];
fclose($sock);
file_put_contents("$tree/.env","CI_ENVIRONMENT = production\napp.baseURL = 'http://127.0.0.1:$port/'\napp.forceGlobalSecureRequests = false\napp.appTimezone = 'UTC'\nlogger.threshold = 4\n");
$root="$tree/writable/cloud/";
file_put_contents($root.'owner.php',"<?php\nreturn ".var_export(['hash'=>Passwords::hash('pw'),'secret'=>'JBSWY3DPEHPK3PXP','sign'=>bin2hex(random_bytes(32))],true).";\n");
$control=Control::init($root.'control.sqlite');
(new Projects($control,$root))->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
unset($control);
$server=null;
try {
    $server=proc_open([PHP_BINARY,'-S',"127.0.0.1:$port",'-t',"$tree/public","$tree/public/index.php"],[1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes,$tree);
    for ($i=0;$i<50 && !@fsockopen('127.0.0.1',$port);$i++) usleep(100000);
    $get=function (string $path) use ($port): array {
        $c=curl_init("http://127.0.0.1:$port$path");
        curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30]);
        $raw=(string)curl_exec($c);
        return [curl_getinfo($c,CURLINFO_RESPONSE_CODE),json_decode($raw,true),$raw];
    };
    [$s,$j]=$get('/api/v1/health');
    verify($s===200 && $j['status']==='online','liveness unchanged');
    [$s,$j]=$get('/api/v1/health/ready');
    verify($s===200 && $j===['ok'=>true,'status'=>'ready'],'ready '.json_encode($j));
    // The console database goes missing (SQLite) or the data folder becomes read-only (a MySQL console database cannot be
    // removed from here): liveness still answers, readiness fails once the short cache expires.
    $mysql=Control::configured()!==null;
    if ($mysql) { @unlink($root.'ready.cache'); chmod($root,0500); } else rename($root.'control.sqlite',$root.'control.moved');
    usleep(3200000);
    [$s,$j,$raw]=$get('/api/v1/health/ready');
    verify($s===503 && $j===['ok'=>false,'status'=>'unavailable'],'not ready without the console database '.$raw);
    verify(!str_contains($raw,'control') && !str_contains($raw,'sqlite'),'no details');
    [$s]=$get('/api/v1/health');
    verify($s===200,'liveness stays cheap');
    if ($mysql) chmod($root,0700); else rename($root.'control.moved',$root.'control.sqlite');
    usleep(3200000);
    [$s]=$get('/api/v1/health/ready');
    verify($s===200,'ready again');
    echo "PASS health: /health stays cheap, /health/ready checks the console database and folder, 503 without details\n";
} finally {
    @chmod($root,0700);
    if ($server) { proc_terminate($server); proc_close($server); }
    $rm=function (string $d) use (&$rm) { foreach (scandir($d) as $f) { if ($f==='.'||$f==='..') continue; $p="$d/$f"; is_dir($p)&&!is_link($p) ? $rm($p) : unlink($p); } rmdir($d); };
    $rm($tmp);
}
