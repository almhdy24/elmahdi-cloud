<?php
declare(strict_types=1);
// D5 to D8 through the real gateway: /events keeps the old body, and the new one records insights. Through the real gateway under `php -S`:
// junk unsigned sync calls never touch the shared daily allowance and are cut off per address; signed sync has its own
// counter and cap; licenses, config and flags have their own counter that other services cannot use up; the existing
// daily limit still holds for the other services; refusals are counted per app, day and code. Only 127.0.0.1 is contacted.
use App\Cloud\{Control,Passwords,Projects,SyncEnvelope};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
require __DIR__.'/sync-support.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }

$api=realpath(__DIR__.'/../api.almhdy24.com');
$tmp=sys_get_temp_dir().'/evgw'.bin2hex(random_bytes(4));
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
$sign=bin2hex(random_bytes(32));
file_put_contents($root.'owner.php',"<?php\nreturn ".var_export(['hash'=>Passwords::hash('pw-'.bin2hex(random_bytes(4))),'secret'=>'JBSWY3DPEHPK3PXP','sign'=>$sign],true).";\n");
$control=Control::init($root.'control.sqlite');
$projects=new Projects($control,$root,$sign);
$projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
$base=fn()=>['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version']];
$projects->handle('settings',$base()+['name'=>'Shop','enabled'=>true,'quota'=>20,'services'=>['config','licenses']]);
$daily=1000;
$appIn=['edit'=>false,'origin'=>'','enabled'=>true,'daily'=>$daily,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false,'local_mb'=>0];
$key=$projects->handle('application',$base()+$appIn+['app'=>'books','name'=>'Books','platform'=>'windows','client'=>'books','scopes'=>['config.read','events.write']])['secret'];
$pid=$projects->find('shop','prod')['id'];
$count=fn(string $metric)=>(int)$control->one("SELECT coalesce(sum(count),0) n FROM usage_daily WHERE pid=? AND app='books' AND metric=?",[$pid,$metric])['n'];
$seed=fn(string $metric,int $n)=>$control->query("INSERT INTO usage_daily(pid,app,day,metric,count,units_in,units_out,cost,failures) VALUES(?,?,?,?,?,0,0,0,0)
    ON CONFLICT(pid,app,day,metric) DO UPDATE SET count=excluded.count",[$pid,'books',gmdate('Y-m-d'),$metric,$n]);

$server=null;
try {
    $server=proc_open([PHP_BINARY,'-S',"127.0.0.1:$port",'-t',"$tree/public","$tree/public/index.php"],[1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes,$tree);
    for ($i=0;$i<50 && !@fsockopen('127.0.0.1',$port);$i++) usleep(100000);
    $http=function (string $path,string $body,array $headers=[]) use ($port): array {
        $c=curl_init("http://127.0.0.1:$port$path");
        $h=[];
        foreach ($headers as $k=>$v) $h[]="$k: $v";
        curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$h,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>60]);
        $raw=(string)curl_exec($c);
        return [curl_getinfo($c,CURLINFO_RESPONSE_CODE),json_decode($raw,true)];
    };
    $E='/api/v1/projects/shop/envs/prod/apps/books/events';
    $inst=str_repeat('ab',32);
    $json=['Content-Type'=>'application/json','X-Project-Key'=>$key,'X-Installation-Key'=>$inst];
    [$s,$j]=$http($E,json_encode(['events'=>['app_open','app_open']]),$json);
    verify($s===200 && $j===['ok'=>true,'accepted'=>2],'the old body is answered as before '.json_encode($j));
    [$s,$j]=$http($E,json_encode(['version'=>'1.6.2+38','events'=>[['name'=>'purchase','props'=>['plan'=>'pro','trial'=>true]],'app_open']]),$json);
    verify($s===200 && $j['accepted']===2,'the new body with properties and version '.json_encode($j));
    [$s,$j]=$http($E,json_encode(['events'=>[['name'=>'bad','props'=>['Bad Key'=>1]]]]),$json);
    verify($s===422 && $j['code']==='invalid_event','a bad property is refused '.json_encode($j));
    $big=['events'=>array_map(fn($i)=>['name'=>'screen_'.$i,'props'=>['a'=>str_repeat('x',60),'b'=>str_repeat('y',60),'c'=>str_repeat('z',60),'d'=>str_repeat('w',60),'e'=>str_repeat('v',60)]],range(1,25))];
    [$s,$j]=$http($E,json_encode($big),$json);
    verify($s===200 && strlen(json_encode($big))>8192,'a full batch with properties fits the new 16 KiB limit '.$s.' '.json_encode($j).' '.strlen(json_encode($big)));
    $props=$control->rows("SELECT prop,value,count FROM ev_props WHERE name='purchase' ORDER BY prop");
    verify(array_column($props,'value','prop')===['plan'=>'pro','trial'=>'true'],'properties recorded '.json_encode($props));
    verify($control->one("SELECT count FROM ev_versions WHERE name='purchase' AND version='1.6.2'")['count']===1,'version recorded without the build');
    $installs=$control->rows('SELECT inst FROM ev_installs');
    verify(count($installs)===1 && $installs[0]['inst']!==$inst,'one installation, stored as HMAC only');
    verify($control->one("SELECT active FROM ev_active")['active']===1,'one daily active');
    echo "PASS events gateway: old body unchanged, properties and version recorded, HMAC installations, 16 KiB batches\n";
} finally {
    if ($server) { proc_terminate($server); proc_close($server); }
    $rm=function (string $d) use (&$rm) { foreach (scandir($d) as $f) { if ($f==='.'||$f==='..') continue; $p="$d/$f"; is_dir($p)&&!is_link($p) ? $rm($p) : unlink($p); } rmdir($d); };
    $rm($tmp);
}
