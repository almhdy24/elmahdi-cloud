<?php
declare(strict_types=1);
use App\Cloud\{BackupDownload,Fault,Owner};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function refused(callable $f,string $code):bool { try { $f(); } catch (Fault $e) { return $e->getMessage()===$code; } return false; }
$dir=sys_get_temp_dir().'/bd'.bin2hex(random_bytes(4)).'/';mkdir($dir,0700);
$a=random_bytes(200000);$b=random_bytes(1000);   // 200000 bytes: several chunks
file_put_contents($dir.'p.backup',$a);file_put_contents($dir.'p.2.backup',$b);
$files=[$dir.'p.backup',$dir.'p.2.backup',$dir.'p.3.backup'];   // the third does not exist
// The digest picks the file; an older backup can be chosen.
$r=BackupDownload::open($files,hash('sha256',$b));
verify($r['bytes']===1000 && $r['digest']===hash('sha256',$b),'older backup chosen by digest');
$out='';$sent=BackupDownload::stream($r['handle'],function (string $c) use (&$out) { $out.=$c; });
verify($sent===1000 && $out===$b,'streamed bytes equal the file');
// Chunked streaming of a larger file reproduces it exactly and the checksum matches what was sent.
$r=BackupDownload::open($files,hash('sha256',$a));
$out='';$chunks=0;BackupDownload::stream($r['handle'],function (string $c) use (&$out,&$chunks) { $out.=$c;$chunks++; });
verify($out===$a && $chunks>=3 && hash('sha256',$out)===$r['digest'] && $r['bytes']===200000,'large file in chunks');
// The handle is checked and kept: rotating or replacing the file while it streams does not change what is sent.
$r=BackupDownload::open($files,hash('sha256',$a));
rename($dir.'p.backup',$dir.'p.3.backup');file_put_contents($dir.'p.backup','replacement');
$out='';BackupDownload::stream($r['handle'],function (string $c) use (&$out) { $out.=$c; });
verify(hash('sha256',$out)===hash('sha256',$a),'rotation mid-download does not corrupt the stream');
// Refusals: unknown digest, malformed digest, nothing kept, and no path or other file can be named.
verify(refused(fn()=>BackupDownload::open($files,hash('sha256','nope')),'wrong_digest'),'unknown digest');
verify(refused(fn()=>BackupDownload::open($files,'../../etc/passwd'),'wrong_digest'),'malformed digest');
verify(refused(fn()=>BackupDownload::open($files,strtoupper(hash('sha256',$b))),'wrong_digest'),'uppercase is not a digest');
verify(refused(fn()=>BackupDownload::open([],hash('sha256',$b)),'wrong_digest'),'no backups');
// The password gate is on the list of re-authenticated actions (Owner source), so a stolen session alone cannot download.
verify(str_contains(file_get_contents(__DIR__.'/../api.almhdy24.com/app/Cloud/Owner.php'),"'app-purge','backup-download']"),'password-gated');
echo "PASS backup download: digest choice, chunked stream, rotation safe, refusals\n";
