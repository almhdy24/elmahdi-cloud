<?php
declare(strict_types=1);
use App\Cloud\{Budget,ClientInfo};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$d=fn(array $server,string $ip,array $trusted=[],?array $bucket=null)=>ClientInfo::describe($server,$ip,$trusted,'owner',120,$bucket);

// Direct client, no proxy.
$r=$d(['REMOTE_ADDR'=>'203.0.113.9'],'203.0.113.9');
verify($r['verdict']==='direct' && $r['remote_addr_is_public'] && $r['proxy_headers_present']===[] && $r['rate_limit']['key']==='owner|203.0.113.9','direct');
// Proxy that PHP does not see through: private peer plus forwarding headers, nothing trusted.
$r=$d(['REMOTE_ADDR'=>'10.0.0.5','HTTP_X_FORWARDED_FOR'=>'198.51.100.7','HTTP_X_REAL_IP'=>'198.51.100.7'],'10.0.0.5');
verify($r['verdict']==='shared_address_likely' && $r['proxy_headers_present']===['X-Forwarded-For','X-Real-IP'] && $r['forwarded_for_differs']===true,'shared');
verify(str_contains($r['advice'],'mod_remoteip'),'advice names the fix');
// The same private peer with a trusted proxy configured is no longer flagged as shared.
$r=$d(['REMOTE_ADDR'=>'10.0.0.5','HTTP_X_FORWARDED_FOR'=>'198.51.100.7'],'198.51.100.7',['10.0.0.5'=>'X-Forwarded-For']);
verify($r['verdict']==='local' && $r['trusted_proxies']===['10.0.0.5'] && $r['trusted_proxy_headers']===['X-Forwarded-For'],'trusted');
// Real address restored by the web server, headers still present.
$r=$d(['REMOTE_ADDR'=>'198.51.100.7','HTTP_X_FORWARDED_FOR'=>'198.51.100.7'],'198.51.100.7');
verify($r['verdict']==='proxy_headers_present' && $r['forwarded_for_differs']===false,'restored');
// Local preview.
verify($d(['REMOTE_ADDR'=>'127.0.0.1'],'127.0.0.1')['verdict']==='local','local');
// Nothing sensitive: header values, cookies and authorization never appear in the answer.
$secret='SECRETVALUE-'.bin2hex(random_bytes(6));
$json=json_encode($d(['REMOTE_ADDR'=>'203.0.113.9','HTTP_COOKIE'=>'__Host-ec='.$secret,'HTTP_AUTHORIZATION'=>'Bearer '.$secret,'HTTP_X_PROJECT_KEY'=>$secret,
    'HTTP_X_FORWARDED_FOR'=>'198.51.100.7, '.$secret,'HTTP_VIA'=>$secret],'203.0.113.9'));
verify(!str_contains($json,$secret) && !str_contains($json,'198.51.100.7'),'no header values');
verify(str_contains($json,'"X-Forwarded-For"') && str_contains($json,'"Via"') && !str_contains($json,'Cookie') && !str_contains($json,'Authorization'),'names only, only proxy names');
// The bucket the diagnostic reports is the one Budget really counts.
$root=sys_get_temp_dir().'/ci'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
verify(Budget::peek($root,'owner','203.0.113.9')===null,'no bucket yet');
Budget::check($root,'owner','203.0.113.9',120);Budget::check($root,'owner','203.0.113.9',120);Budget::check($root,'owner','203.0.113.10',120);
$b=Budget::peek($root,'owner','203.0.113.9');
verify($b['used']===2 && $b['resets_in']>0 && $b['resets_in']<=60,'peek counts this address only');
verify(Budget::peek($root,'owner','203.0.113.10')['used']===1 && Budget::peek($root,'feedback','203.0.113.9')===null,'groups and addresses are separate');
echo "PASS client diagnostic: verdicts, no header values, bucket peek\n";
