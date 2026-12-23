<?php
declare(strict_types=1);
// A2: one phone must not be able to switch an app off for everybody. Through the real gateway under `php -S`:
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
$tmp=sys_get_temp_dir().'/quota'.bin2hex(random_bytes(4));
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
$daily=20;
$appIn=['edit'=>false,'origin'=>'','enabled'=>true,'daily'=>$daily,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false,'local_mb'=>0];
$key=$projects->handle('application',$base()+$appIn+['app'=>'books','name'=>'Books','platform'=>'windows','client'=>'books','scopes'=>['config.read','licenses.use','sync.use','notices.read']])['secret'];
$projects->handle('trial-settings',$base()+['app'=>'books','enabled'=>true,'days'=>7,'features'=>['sync']]);
$projects->handle('sync-switches',$base()+['app'=>'books','sync_enabled'=>true,'sync_relay_enabled'=>true,'sync_min_protocol'=>1]);
$pid=$projects->find('shop','prod')['id'];
$count=fn(string $metric)=>(int)$control->one("SELECT coalesce(sum(count),0) n FROM usage_daily WHERE pid=? AND app='books' AND metric=?",[$pid,$metric])['n'];
$seed=fn(string $metric,int $n)=>$control->query("INSERT INTO usage_daily(pid,app,day,metric,count,units_in,units_out,cost,failures) VALUES(?,?,?,?,?,0,0,0,0)
    ON CONFLICT(pid,app,day,metric) DO UPDATE SET count=excluded.count",[$pid,'books',gmdate('Y-m-d'),$metric,$n]);

$server=null;
try {
    $server=proc_open([PHP_BINARY,'-S',"127.0.0.1:$port",'-t',"$tree/public","$tree/public/index.php"],[1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes,$tree);
    for ($i=0;$i<50 && !@fsockopen('127.0.0.1',$port);$i++) usleep(100000);
    $http=function (string $path,string $body,array $headers=[],string $method='POST') use ($port): array {
        $c=curl_init("http://127.0.0.1:$port$path");
        $h=[];
        foreach ($headers as $k=>$v) $h[]="$k: $v";
        curl_setopt_array($c,[CURLOPT_CUSTOMREQUEST=>$method]+($method==='GET'?[]:[CURLOPT_POSTFIELDS=>$body])+[CURLOPT_HTTPHEADER=>$h,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>60]);
        $raw=(string)curl_exec($c);
        return [curl_getinfo($c,CURLINFO_RESPONSE_CODE),json_decode($raw,true)];
    };
    $A='/api/v1/projects/shop/envs/prod/apps/books/';
    $json=['Content-Type'=>'application/json','X-Project-Key'=>$key,'X-Installation-Key'=>str_repeat('ab',32)];
    $junk=['X-Sync-Group'=>sync_id(),'X-Sync-Device'=>sync_id(),'X-Sync-Timestamp'=>(string)(int)floor(microtime(true)*1000),
        'X-Sync-Nonce'=>SyncEnvelope::b64u(random_bytes(16)),'X-Sync-Signature'=>SyncEnvelope::b64u(random_bytes(64))];
    // Config and installation checks need neither the environment store nor disk budget calculations.
    $store=$root.$pid.'_books.sqlite';
    rename($store,$store.'.away');
    verify($http($A.'config','',$json,'GET')[0]===200,'config independent of storage');
    verify($http($A.'licenses/check','{}',$json)[0]===200,'tokenless check independent of storage');
    rename($store.'.away',$store);

    $seed('requests',0);
    verify($count('svc.config')===1 && $count('svc.licenses')===1 && $count('status.2xx')===2,'service and status counts');
    // 1. A flood of junk, unsigned sync calls, more than the whole daily allowance.
    $codes=[];
    for ($i=0;$i<$daily+20;$i++) { [$s,$j]=$http($A.'sync/hello','{}',$junk+$json); $codes[$j['code'] ?? $s]=($codes[$j['code'] ?? $s] ?? 0)+1; }
    verify($count('requests')===0 && $count('sync')===0,'junk sync is not metered: requests '.$count('requests').', sync '.$count('sync'));
    verify(($codes['too_many'] ?? 0)>0,'junk sync is cut off per address after a few failures '.json_encode($codes));
    verify($count('refused.too_many')>0,'refusals are counted per app and code');
    verify($count('svc.sync')===$daily+20 && $count('status.4xx')===$daily+20,'rejected requests counted');
    // 2. The real licence check still answers.
    [$s,$j]=$http($A.'licenses/check','{}',$json);
    verify($s===200 && $j['ok']===true,'licenses/check after a junk sync flood '.json_encode($j));
    // The address stays blocked for sync until its minute ends; simulate that by dropping the per-minute buckets.
    [$s,$j]=$http($A.'sync/hello','{}',$junk+$json);
    verify($s===429 && $j['code']==='too_many','the failing address is still refused within the minute');
    foreach (glob($root.'rate-*') as $f) unlink($f);
    // 3. Signed sync at its own cap cannot block licenses, config or flags.
    $founder=ed_key(random_bytes(32));
    $G=sync_id();
    $P=$A.'sync/';
    $signed=function (string $route,array $body) use ($http,$P,$json,$founder,$G): array {
        $raw=$body===[] ? '{}' : json_encode($body,JSON_UNESCAPED_SLASHES);
        $h=sync_headers($founder,$G,$P.$route,$raw,(int)floor(microtime(true)*1000));
        $names=['x-sync-group'=>'X-Sync-Group','x-sync-device'=>'X-Sync-Device','x-sync-timestamp'=>'X-Sync-Timestamp','x-sync-nonce'=>'X-Sync-Nonce','x-sync-signature'=>'X-Sync-Signature'];
        $out=[];
        foreach ($h as $n=>$v) $out[$names[$n]]=$v;
        return $http($P.$route,$raw,$out+$json);
    };
    [$s,$j]=$http($A.'licenses/trial/start','{}',$json);
    verify($s===200,'trial started '.json_encode($j));
    [$s,$j]=$signed('group/create',['group'=>$G,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($founder['pub'])]);
    verify($s===200,'signed group/create '.json_encode($j));
    verify($count('sync')===1,'signed sync counts in its own metric ('.$count('sync').')');
    $before=$count('requests');
    $seed('sync',App\Controllers\Gateway::SYNC_DAILY);
    [$s,$j]=$signed('status',[]);
    verify($s===429 && $j['code']==='daily_limit','signed sync stops at its own cap '.json_encode($j));
    [$s,$j]=$http($A.'licenses/check','{}',$json);
    verify($s===200,'licenses/check with sync at its cap');
    [$s,$j]=$http($A.'config','',$json,'GET');
    verify($s===200,'config with sync at its cap '.json_encode($j));
    $bucket=hash('sha256',"app\0".$pid.'/books');
    file_put_contents($root.'rate-'.substr($bucket,0,2),json_encode([$bucket=>[time()+60,1200]]));
    $before=$count('requests');
    [$s,$j]=$http($A.'notices','',$json,'GET');
    verify($s===429 && $j['code']==='too_many' && $count('requests')===$before,'minute before daily');
    [$s,$j]=$signed('status',[]);
    verify($s===429 && $j['code']==='too_many','sync minute before daily');
    verify($http($A.'licenses/check','{}',$json)[0]===200 && $http($A.'config','',$json,'GET')[0]===200,'protected minute');
    foreach (glob($root.'rate-*') as $f) unlink($f);
    // 4. Licenses, config and flags keep working when the shared allowance is used up by other services.
    $seed('requests',$daily);
    [$s,$j]=$http($A.'notices','',$json,'GET');
    verify($s===429 && $j['code']==='daily_limit','the shared daily limit still holds for other services '.json_encode($j));
    [$s,$j]=$http($A.'licenses/check','{}',$json);
    verify($s===200,'licenses/check with the shared allowance used up '.json_encode($j));
    verify($count('refused.daily_limit')>=2,'daily_limit refusals are counted ('.$count('refused.daily_limit').')');
    // 5. ...and they have a cap of their own.
    $seed('requests.core',$daily);
    [$s,$j]=$http($A.'licenses/check','{}',$json);
    verify($s===429 && $j['code']==='daily_limit','licenses have their own cap');
    echo "PASS quota isolation: junk sync not metered and cut off per address, signed sync has its own cap, licenses/config/flags have a reserved counter, refusals counted\n";
} finally {
    if ($server) { proc_terminate($server); proc_close($server); }
    $rm=function (string $d) use (&$rm) { foreach (scandir($d) as $f) { if ($f==='.'||$f==='..') continue; $p="$d/$f"; is_dir($p)&&!is_link($p) ? $rm($p) : unlink($p); } rmdir($d); };
    $rm($tmp);
}
