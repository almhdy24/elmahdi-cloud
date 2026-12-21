<?php
declare(strict_types=1);
use App\Cloud\{Budget,Fault};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$dir=sys_get_temp_dir().'/bd'.bin2hex(random_bytes(4)).'/';mkdir($dir,0700);
for ($i=0;$i<3;$i++) Budget::check($dir,'g','1.2.3.4',3);
try { Budget::check($dir,'g','1.2.3.4',3); verify(false,'fourth call must be refused'); }
catch (Fault $e) { verify($e->getMessage()==='too_many' && $e->getCode()===429 && $e->details['retry_after']>=1 && $e->details['retry_after']<=60,'429 with retry_after'); }
// Other clients and groups are unaffected; the counters live in files, so a new process sees the same state.
Budget::check($dir,'g','5.6.7.8',3);
Budget::check($dir,'other','1.2.3.4',3);
verify(count(glob($dir.'rate-*'))>=1);
$out=shell_exec('php -r '.escapeshellarg('require "'.__DIR__.'/../api.almhdy24.com/vendor/autoload.php"; try { App\Cloud\Budget::check("'.$dir.'","g","1.2.3.4",3); echo "allowed"; } catch (App\Cloud\Fault $e) { echo $e->getMessage(); }'));
verify($out==='too_many','limit survives a new process: '.$out);
// Soft shared cap (audit F-12): free up to 30, then a growing delay, never a refusal below the hard ceiling.
$d=sys_get_temp_dir().'/bs'.bin2hex(random_bytes(4)).'/';mkdir($d,0700);
for ($i=1;$i<=30;$i++) verify(Budget::soft($d,'owner-credentials','all',30,600)===0,'free requests cost nothing '.$i);
verify(Budget::soft($d,'owner-credentials','all',30,600)===40,'31st request waits 40 ms');
for ($i=32;$i<=100;$i++) $w=Budget::soft($d,'owner-credentials','all',30,600);
verify($w===2000 || $w===(100-30)*40 && $w<=2000,'delay is capped at 2 s: '.$w);
for ($i=101;$i<=600;$i++) Budget::soft($d,'owner-credentials','all',30,600);
try { Budget::soft($d,'owner-credentials','all',30,600); verify(false,'601st must be refused'); } catch (Fault $e) { verify($e->getMessage()==='too_many','hard ceiling refuses'); }
// A flooding address is refused on its own while the owner's address is not: the per-address limit stays hard.
for ($i=0;$i<10;$i++) Budget::check($d,'credentials','203.0.113.50',10);
try { Budget::check($d,'credentials','203.0.113.50',10); verify(false); } catch (Fault $e) { verify($e->getMessage()==='too_many','attacker address refused'); }
Budget::check($d,'credentials','198.51.100.7',10);   // the owner's address is unaffected
// F-10: 400 distinct clients that all land in one file never refuse another client, and the newest client is always counted.
$prefix=substr(hash('sha256',"flood\0victim"),0,2);$n=0;
for ($i=0;$n<400;$i++) { $c='c'.$i; if (str_starts_with(hash('sha256',"flood\0".$c),$prefix)) { Budget::check($d,'flood',$c,5);$n++; } }
Budget::check($d,'flood','victim',5);
verify(Budget::peek($d,'flood','victim')['used']===1,'a client in a crowded file is still counted and never refused');
$rows=json_decode(file_get_contents($d.'rate-'.$prefix),true);verify(count($rows)<=256,'file stays bounded: '.count($rows));
array_map('unlink',glob($d.'*'));rmdir($d);
array_map('unlink',glob($dir.'*'));rmdir($dir);
echo "PASS persistent rate limits with Retry-After, soft shared cap, no lockout by crowding\n";
