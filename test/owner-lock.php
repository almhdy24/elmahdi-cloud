<?php
declare(strict_types=1);
// A5: an unauthenticated owner request must never take the exclusive gateway lock (that made every app request answer
// 503 busy). Through the real gateway under `php -S`; the test itself holds a shared lock as a running app request would.
use App\Cloud\{Control,Passwords,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$api=realpath(__DIR__.'/../api.almhdy24.com');
$tmp=sys_get_temp_dir().'/olock'.bin2hex(random_bytes(4));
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
$password='pw-'.bin2hex(random_bytes(6));
file_put_contents($root.'owner.php',"<?php\nreturn ".var_export(['hash'=>Passwords::hash($password),'secret'=>'JBSWY3DPEHPK3PXP','sign'=>bin2hex(random_bytes(32))],true).";\n");
$control=Control::init($root.'control.sqlite');
$projects=new Projects($control,$root);
$projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
// An owner session, as a login would have stored it.
$token=bin2hex(random_bytes(32));
$control->query('INSERT INTO sessions VALUES(?,?,?,?,?)',[hash('sha256',$token),time(),time(),time()+3600,3600]);
$server=null;
try {
    $server=proc_open([PHP_BINARY,'-S',"127.0.0.1:$port",'-t',"$tree/public","$tree/public/index.php"],[1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes,$tree);
    for ($i=0;$i<50 && !@fsockopen('127.0.0.1',$port);$i++) usleep(100000);
    $owner=function (string $action,array $body,bool $session) use ($port,$token): array {
        $c=curl_init("http://127.0.0.1:$port/api/v1/owner/$action");
        $h=['Content-Type: application/json','X-Cloud-Console: 1','Origin: https://panel.almhdy24.com'];
        if ($session) $h[]='Cookie: __Host-ec='.$token;
        curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode((object)$body),CURLOPT_HTTPHEADER=>$h,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>60]);
        $raw=(string)curl_exec($c);
        return [curl_getinfo($c,CURLINFO_RESPONSE_CODE),json_decode($raw,true)];
    };
    file_put_contents("$tree/writable/logs/log-2020-01-01.log",'old');
    [$s,$j]=$owner('view',[],false);
    verify($s===401 && $j['code']==='session','server up, anonymous view refused '.json_encode($j));
    verify(is_file("$tree/writable/logs/log-2020-01-01.log"),'an anonymous request does not touch the logs');
    $app=fopen($root.'gate.lock','c');
    verify(flock($app,LOCK_SH|LOCK_NB),'the test holds the shared lock like a running app request');
    foreach (['restore','trash-purge'] as $action) {
        [$s,$j]=$owner($action,[],false);
        verify($s===401 && $j['code']==='session','anonymous '.$action.' is refused for its session, not answered busy '.json_encode($j));
        [$s,$j]=$owner($action,['project'=>'shop','env'=>'prod','password'=>'wrong'],true);
        verify($s===403,'wrong password on '.$action.' is refused before any exclusive lock '.json_encode($j));
    }
    // A real restore (session and password accepted) still waits for running app requests.
    [$s,$j]=$owner('restore',['project'=>'shop','env'=>'prod','version'=>1,'digest'=>str_repeat('a',64),'password'=>$password],true);
    verify($s===503 && $j['code']==='busy','an authenticated restore still excludes app requests '.json_encode($j));
    flock($app,LOCK_UN);fclose($app);
    [$s,$j]=$owner('restore',['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version'],'digest'=>str_repeat('a',64),'password'=>$password],true);
    verify($s!==503 && in_array($j['code'] ?? '',['pause_first','wrong_digest'],true),'with no app request running the restore runs '.json_encode($j));
    verify(!is_file("$tree/writable/logs/log-2020-01-01.log"),'a signed-in owner request removes logs older than 30 days');
    echo "PASS owner lock: anonymous or wrong-password restore and trash-purge never take the exclusive lock; a real restore still does\n";
} finally {
    if ($server) { proc_terminate($server); proc_close($server); }
    $rm=function (string $d) use (&$rm) { foreach (scandir($d) as $f) { if ($f==='.'||$f==='..') continue; $p="$d/$f"; is_dir($p)&&!is_link($p) ? $rm($p) : unlink($p); } rmdir($d); };
    $rm($tmp);
}
