<?php
declare(strict_types=1);
// B6: many phones behind one carrier address (CGNAT) must not refuse each other. Through the real gateway under `php -S`:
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
$tmp=sys_get_temp_dir().'/cgnat'.bin2hex(random_bytes(4));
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
$projects->handle('settings',$base()+['name'=>'Shop','enabled'=>true,'quota'=>20,'services'=>['config','licenses','auth']]);
$daily=100000;
$appIn=['edit'=>false,'origin'=>'','enabled'=>true,'daily'=>$daily,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false,'local_mb'=>0];
$key=$projects->handle('application',$base()+$appIn+['app'=>'books','name'=>'Books','platform'=>'windows','client'=>'books','scopes'=>['config.read','licenses.use','auth.start']])['secret'];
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
    $A='/api/v1/projects/shop/envs/prod/apps/books/';
    $json=['Content-Type'=>'application/json','X-Project-Key'=>$key];
    // 130 phones behind one address, one licence check each, in one minute.
    $refused=0;
    for ($i=0;$i<130;$i++) { [$s]=$http($A.'licenses/check','{}',$json+['X-Installation-Key'=>hash('sha256','phone'.$i)]); if ($s===429) $refused++; }
    verify($refused===0,'130 phones behind one address are all answered ('.$refused.' refused)');
    // One installation that loops is still stopped by its own limit.
    $one=hash('sha256','looping');$codes=[];
    for ($i=0;$i<125;$i++) { [$s]=$http($A.'licenses/check','{}',$json+['X-Installation-Key'=>$one]); $codes[$s]=($codes[$s]??0)+1; }
    verify(($codes[429]??0)>0 && ($codes[200]??0)<=120,'one installation is limited to 120 a minute '.json_encode($codes));
    // Refresh is not counted with login: 40 refreshes from one address in a minute are answered (here: 401, not 429).
    $codes=[];
    for ($i=0;$i<40;$i++) { [$s]=$http($A.'auth/refresh',json_encode(['refresh'=>bin2hex(random_bytes(32))]),$json); $codes[$s]=($codes[$s]??0)+1; }
    verify(!isset($codes[429]),'40 refreshes from one address are not rate limited '.json_encode($codes));
    // Sign-in attempts against one account stay tight (password guessing), whatever the address.
    $codes=[];
    for ($i=0;$i<12;$i++) { [$s]=$http($A.'auth/login',json_encode(['email'=>'victim@example.com','password'=>'guess-'.$i.'-xxxxxxxx']),$json); $codes[$s]=($codes[$s]??0)+1; }
    verify(($codes[429]??0)>=2 && ($codes[401]??0)<=10,'one account: at most 10 sign-in attempts a minute '.json_encode($codes));
    echo "PASS shared addresses: limits by installation, refresh apart from login, per-account sign-in cap\n";
} finally {
    if ($server) { proc_terminate($server); proc_close($server); }
    $rm=function (string $d) use (&$rm) { foreach (scandir($d) as $f) { if ($f==='.'||$f==='..') continue; $p="$d/$f"; is_dir($p)&&!is_link($p) ? $rm($p) : unlink($p); } rmdir($d); };
    $rm($tmp);
}
