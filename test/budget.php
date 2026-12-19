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
array_map('unlink',glob($dir.'*'));rmdir($dir);
echo "PASS persistent rate limits with Retry-After\n";
