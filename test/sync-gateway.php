<?php
declare(strict_types=1);
// Sync relay through the real gateway (Gateway.php, Routes.php) under `php -S` on a throwaway copy of the API tree.
// Checks what only the HTTP layer can show: the gateway runs first (key, scope, content type, size, meter), the 13 contract paths,
// the signed path is the real request path, licence through the existing licence service (a trial), kill switches published by
// the owner action, Retry-After, metering by size, and that the logs hold no ids, keys or bodies. Only 127.0.0.1 is contacted.
use App\Cloud\{Control,Passwords,Projects,SyncDb,SyncEnvelope};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
require __DIR__.'/sync-support.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
set_error_handler(static function (int $n,string $m,string $f,int $l) { if (!(error_reporting() & $n)) return false; throw new ErrorException($m,0,$n,$f,$l); });
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }

$api=realpath(__DIR__.'/../api.almhdy24.com');
$tmp=sys_get_temp_dir().'/syncgw'.bin2hex(random_bytes(4));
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
$appIn=['edit'=>false,'origin'=>'','enabled'=>true,'daily'=>100000,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false,'local_mb'=>0];
$key=$projects->handle('application',$base()+$appIn+['app'=>'books','name'=>'Books','platform'=>'windows','client'=>'books','scopes'=>['config.read','licenses.use','sync.use']])['secret'];
$plain=$projects->handle('application',$base()+$appIn+['app'=>'plain','name'=>'Plain','platform'=>'windows','client'=>'plain','scopes'=>['config.read','licenses.use']])['secret'];
$projects->handle('application',['origin'=>'https://web.example.com']+$base()+$appIn+['app'=>'webapp','name'=>'Web','platform'=>'web','client'=>'web','scopes'=>['config.read','sync.use']]);
$projects->handle('trial-settings',$base()+['app'=>'books','enabled'=>true,'days'=>7,'features'=>['sync']]);

$server=null;
$fails=0;
try {
    $server=proc_open([PHP_BINARY,'-S',"127.0.0.1:$port",'-t',"$tree/public","$tree/public/index.php"],[1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes,$tree);
    for ($i=0;$i<50 && !@fsockopen('127.0.0.1',$port);$i++) usleep(100000);
    $http=function (string $path,string $body,array $headers=[],string $method='POST') use ($port): array {
        $c=curl_init("http://127.0.0.1:$port$path");
        $h=[];
        foreach ($headers as $k=>$v) $h[]="$k: $v";
        curl_setopt_array($c,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$h,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_TIMEOUT=>60]);
        $raw=(string)curl_exec($c);
        $status=curl_getinfo($c,CURLINFO_RESPONSE_CODE);
        $split=curl_getinfo($c,CURLINFO_HEADER_SIZE);
        $out=[];
        foreach (explode("\r\n",substr($raw,0,$split)) as $line) if (str_contains($line,':')) { [$k,$v]=explode(':',$line,2); $out[strtolower(trim($k))]=trim($v); }
        return [$status,json_decode(substr($raw,$split),true),$out];
    };
    $P='/api/v1/projects/shop/envs/prod/apps/books/sync/';
    $inst=str_repeat('ab',32);
    $json=['Content-Type'=>'application/json','X-Project-Key'=>$key,'X-Installation-Key'=>$inst];
    $signed=function (array $k,string $gid,string $route,array|string $body,array $extra=[]) use ($http,$P,$json): array {
        $raw=is_string($body) ? $body : ($body===[] ? '{}' : json_encode($body,JSON_UNESCAPED_SLASHES));
        $h=sync_headers($k,$gid,$P.$route,$raw,(int)floor(microtime(true)*1000));
        $names=['x-sync-group'=>'X-Sync-Group','x-sync-device'=>'X-Sync-Device','x-sync-timestamp'=>'X-Sync-Timestamp','x-sync-nonce'=>'X-Sync-Nonce','x-sync-signature'=>'X-Sync-Signature'];
        $out=[];
        foreach ($h as $n=>$v) $out[$names[$n]]=$v;
        return [$http($P.$route,$raw,$extra+$out+$json),$out,$raw];
    };
    $founder=ed_key(random_bytes(32));
    $G=sync_id();
    $create=['group'=>$G,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($founder['pub'])];

    // The gateway runs first: no key, a key without the scope, wrong content type, too large, unknown or non-canonical path.
    [$s,$j]=$http($P.'status','{}',['Content-Type'=>'application/json']);
    verify($s===403 && $j==['ok'=>false,'code'=>'denied','message_key'=>'denied'],'missing app key '.json_encode($j));
    [$s,$j]=$http('/api/v1/projects/shop/envs/prod/apps/plain/sync/status','{}',['Content-Type'=>'application/json','X-Project-Key'=>$plain]);
    verify($s===403 && $j['code']==='denied','key without sync.use');
    [$s,$j]=$http($P.'status','{}',['Content-Type'=>'text/plain','X-Project-Key'=>$key]);
    verify($s===415 && $j['code']==='json_required','JSON only');
    [$s,$j]=$http($P.'hello',str_repeat(' ',70000),$json);
    verify($s===413 && $j['code']==='too_large','small routes keep a small body limit');
    [$s,$j]=$http($P.'group-create','{}',$json);
    verify($s===404 && $j['code']==='not_found','only the canonical two-segment path');
    [$s,$j]=$http($P.'blobs/put','{}',$json);
    verify($s===404,'reserved blob routes are not served (contract 8.3: Prompt 2/4)');
    [$s,$j]=$http($P.'status','{}',$json,'GET');
    verify($s===404 || $s===405,'POST only');
    // Switched off by default: every route but status answers 503 with a long Retry-After.
    [[$s,$j,$h]]=$signed($founder,$G,'group/create',$create);
    verify($s===503 && $j['code']==='sync_disabled' && $h['retry-after']==='3600','off by default '.json_encode($j));
    $projects->handle('sync-switches',$base()+['app'=>'books','sync_enabled'=>true,'sync_relay_enabled'=>false,'sync_min_protocol'=>1]);
    [[$s,$j]]=$signed($founder,$G,'group/create',$create);
    verify($s===503 && $j['code']==='relay_disabled','relay switch');
    $projects->handle('sync-switches',$base()+['app'=>'books','sync_enabled'=>true,'sync_relay_enabled'=>true,'sync_min_protocol'=>1]);
    // Licence through the existing licence service: none, then an active trial of this installation.
    [[$s,$j]]=$signed($founder,$G,'group/create',$create);
    verify($s===402 && $j['code']==='licence_required','no licence, no group');
    [$s,$j]=$http('/api/v1/projects/shop/envs/prod/apps/books/licenses/trial/start','{}',$json);
    verify($s===200 && $j['ok']===true,'trial started '.json_encode($j));
    [[$s,$j]]=$signed($founder,$G,'group/create',$create,['X-Installation-Key'=>str_repeat('cd',32)]);
    verify($s===402,'another installation has no licence');
    [[$s,$j]]=$signed($founder,$G,'group/create',$create);
    verify($s===200 && $j===['ok'=>true],'group/create '.json_encode($j));
    [[$s,$j],$hdr,$raw]=$signed($founder,$G,'status',[]);
    verify($s===200 && $j['flags']===['min_protocol'=>1,'relay_enabled'=>true,'sync_enabled'=>true] && $j['limits']['body_bytes']===9437184,'status '.json_encode($j));
    [$s,$j]=$http($P.'status',$raw,$hdr+$json);
    verify($s===401 && $j['code']==='replayed_request','replay through HTTP');
    [[$s,$j]]=$signed($founder,$G,'hello',['protocol'=>1,'min_protocol'=>1,'schema'=>1,'group'=>$G,'device'=>$founder['id'],'replica'=>sync_id(),'time_ms'=>(int)floor(microtime(true)*1000)]);
    verify($s===200 && $j['hello']['peer_id']==='relay' && $j['hello']['vector']===[] && is_int($j['server_time_ms']),'hello');
    $phone=ed_key(random_bytes(32));
    [[$s,$j]]=$signed($founder,$G,'devices/add',['admin'=>false,'platform'=>'android','sign_pub'=>SyncEnvelope::b64u($phone['pub'])]);
    verify($s===200,'devices/add');
    [[$s,$j]]=$signed($phone,$G,'devices/list',[]);
    verify($s===200 && count($j['devices'])===2,'devices/list');
    $R=sync_id();
    $envs=[sync_envelope($founder,$G,$R,1,'b',random_bytes(700000)),sync_envelope($founder,$G,$R,2)];
    $pushBody=json_encode(['batches'=>array_map([SyncEnvelope::class,'b64u'],$envs)]);
    [[$s,$j]]=$signed($founder,$G,'push',$pushBody,['Idempotency-Key'=>substr(hash('sha256',$pushBody),0,32)]);
    verify($s===200 && $j['accepted']===2 && $j['rejected']===[],'push of about 1 MiB '.json_encode($j));
    [[$s,$j,$h]]=$signed($founder,$G,'push',$pushBody,['Idempotency-Key'=>substr(hash('sha256',$pushBody),0,32)]);
    verify($s===200 && $j['accepted']===2 && ($h['idempotent-replay'] ?? '')==='true','a retried push with the same Idempotency-Key gets the stored answer');
    [[$s,$j]]=$signed($founder,$G,'push',$pushBody);
    verify($s===200 && $j['accepted']===0 && $j['duplicates']===2,'without the key it is still idempotent by position');
    [[$s,$j]]=$signed($phone,$G,'pull',['cursor'=>0,'limit'=>200]);
    verify($s===200 && count($j['batches'])===2 && SyncEnvelope::unb64u($j['batches'][0])===$envs[0] && $j['next_cursor']===2,'pull');
    [[$s,$j]]=$signed($phone,$G,'ack',['cursor'=>2]);
    verify($s===200,'ack');
    [[$s,$j]]=$signed($founder,$G,'snapshot/put',['cursor'=>2,'snapshot'=>SyncEnvelope::b64u(sync_envelope($founder,$G,$R,2,'s'))]);
    verify($s===200 && $j['complete']===true,'snapshot/put');
    [[$s,$j]]=$signed($phone,$G,'snapshot/get',[]);
    verify($s===200 && $j['cursor']===2 && is_string($j['snapshot']),'snapshot/get');
    $rv=sync_id();
    [$s,$j]=$http($P.'pair/post',json_encode(['rendezvous'=>$rv,'slot'=>'req','box'=>SyncEnvelope::b64u('box')]),$json);
    verify($s===200,'pair/post (unsigned)');
    [$s,$j]=$http($P.'pair/post',json_encode(['rendezvous'=>$rv,'slot'=>'req','box'=>SyncEnvelope::b64u('box2')]),$json);
    verify($s===409 && $j['code']==='pairing_slot_used','pair slot write-once');
    [$s,$j]=$http($P.'pair/get',json_encode(['rendezvous'=>$rv,'slot'=>'req']),$json);
    verify($s===200 && $j['box']===SyncEnvelope::b64u('box'),'pair/get');
    [[$s,$j]]=$signed($phone,$G,'devices/revoke',['device'=>$phone['id']]);
    verify($s===200,'devices/revoke');
    [[$s,$j]]=$signed($phone,$G,'pull',['cursor'=>0]);
    verify($s===403 && $j['code']==='device_revoked','revoked');
    // Web apps: the browser preflight may send the signature headers.
    [$s,,$h]=$http('/api/v1/projects/shop/envs/prod/apps/webapp/sync/status','',['Origin'=>'https://web.example.com','Access-Control-Request-Method'=>'POST'],'OPTIONS');
    verify($s===204 && str_contains($h['access-control-allow-headers'] ?? '','X-Sync-Signature'),'CORS preflight allows the X-Sync-* headers');
    // Metering: the gateway's request meter, and sync's own counters by size and outcome only.
    $pid=$projects->find('shop','prod')['id'];
    // Since A2 (docs/AUDIT/REVIEW-2026-12-23.md) sync has its own counters: signed calls on `sync`, pairing on `sync.pair`,
    // and neither touches the shared `requests` allowance (here only the trial start and licence calls count there).
    $metric=fn(string $m)=>(int)$control->one("SELECT coalesce(sum(count),0) n FROM usage_daily WHERE pid=? AND app='books' AND metric=?",[$pid,$m])['n'];
    verify($metric('sync')>=15 && $metric('sync.pair')===3 && $metric('requests')<=3,'sync is metered on its own counters (sync '.$metric('sync').', pair '.$metric('sync.pair').', requests '.$metric('requests').')');
    $u=SyncDb::open($root)->one("SELECT requests,errors,bytes_in,bytes_out FROM sync_usage WHERE app='books'");
    verify($u['requests']>=15 && $u['errors']>=5 && $u['bytes_in']>2*700000 && $u['bytes_out']>700000,'sync usage by size '.json_encode($u));
    // Privacy: nothing identifying or secret reaches the logs.
    $logs='';
    foreach (glob("$tree/writable/logs/*") ?: [] as $f) $logs.=(string)file_get_contents($f);
    foreach ([$G,$founder['id'],$phone['id'],$R,$key,$inst,substr(SyncEnvelope::b64u($envs[1]),0,40),$rv] as $secretish) verify(!str_contains($logs,$secretish),'logs hold no ids, keys or bodies');
    verify(!str_contains($logs,'Cloud failure'),'no unexpected failure was logged: '.substr($logs,0,300));
    // Emergency brake in .env: every route but status stops at once, without the console.
    file_put_contents("$tree/.env","sync.disabled = true\n",FILE_APPEND);
    [[$s,$j,$h]]=$signed($founder,$G,'devices/list',[]);
    verify($s===503 && $j['code']==='sync_disabled' && $h['retry-after']==='3600','sync.disabled in .env stops sync');
    echo "ALL SYNC GATEWAY TESTS PASSED\n";
} catch (Throwable $e) {
    $fails=1;
    echo 'FAIL ',$e->getMessage(),"\n";
    foreach (glob("$tree/writable/logs/*") ?: [] as $f) echo substr((string)file_get_contents($f),-1500),"\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    $rm=function (string $d) use (&$rm) { foreach (scandir($d) as $f) { if ($f==='.'||$f==='..') continue; $p="$d/$f"; is_link($p)||!is_dir($p) ? unlink($p) : $rm($p); } rmdir($d); };
    $rm($tmp);
}
exit($fails);
