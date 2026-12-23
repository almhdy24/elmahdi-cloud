<?php
declare(strict_types=1);
// Feature 3: encrypted off-host backups. Round trip, tampering, truncation, reordering, wrong key, the run with a fake
// transport (nothing leaves the machine) and the 14-day retention.
use App\Cloud\{Fault,Offsite};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function code(callable $f):string { try { $f(); return 'ok'; } catch (Fault $e) { return $e->getMessage(); } }
$dir=sys_get_temp_dir().'/off'.bin2hex(random_bytes(4));mkdir($dir,0700);mkdir("$dir/r2",0700);mkdir("$dir/tmp",0700);
try {
    verify(code(fn()=>Offsite::key(''))==='backup_key_missing' && code(fn()=>Offsite::key(base64_encode('short')))==='backup_key_missing','a missing or short key refuses');
    $key=Offsite::key(base64_encode(random_bytes(32)));
    $round=function (string $plain) use ($dir,$key): array {
        $in="$dir/p".bin2hex(random_bytes(3));file_put_contents($in,$plain);
        Offsite::encryptFile($in,"$in.enc",$key);
        Offsite::decryptFile("$in.enc","$in.out",$key);
        return [file_get_contents("$in.out"),file_get_contents("$in.enc"),"$in.enc"];
    };
    foreach (['',random_bytes(10),random_bytes(Offsite::CHUNK),random_bytes(2*Offsite::CHUNK+12345)] as $i=>$plain) {
        [$back,$enc]=$round($plain);
        verify($back===$plain,'round trip '.$i.' ('.strlen($plain).' bytes)');
        verify(strlen($plain)<16 || !str_contains($enc,substr($plain,0,16)),'no plaintext in the file '.$i);
    }
    [, $enc, $file]=$round(random_bytes(2*Offsite::CHUNK+100));
    $bad=function (string $content,string $label) use ($dir,$key) {
        file_put_contents("$dir/bad.enc",$content);@unlink("$dir/bad.out");
        verify(code(fn()=>Offsite::decryptFile("$dir/bad.enc","$dir/bad.out",$key))==='backup_corrupt' && !is_file("$dir/bad.out"),$label);
    };
    $flip=$enc;$flip[100]=chr(ord($flip[100])^1);
    $bad($flip,'a flipped byte is refused and no output is left');
    $chunk=4+Offsite::CHUNK+16;
    $bad(substr($enc,0,20+2*$chunk),'a file cut after a whole chunk is refused (the last chunk is missing)');
    $bad(substr($enc,0,20).substr($enc,20+$chunk,$chunk).substr($enc,20,$chunk).substr($enc,20+2*$chunk),'swapped chunks are refused');
    $bad($enc.'x','trailing bytes are refused');
    verify(code(fn()=>Offsite::decryptFile($file,"$dir/wrong.out",Offsite::key(base64_encode(random_bytes(32)))))==='backup_corrupt','another key cannot decrypt');
    // A run with a fake transport.
    file_put_contents("$dir/a.sqlite",random_bytes(5000));file_put_contents("$dir/owner.php",'<?php return [];');
    $put=function (string $k,string $f) use ($dir) { @mkdir(dirname("$dir/r2/$k"),0700,true); copy($f,"$dir/r2/$k"); };
    $list=function (string $prefix) use ($dir): array { $out=[]; foreach (glob("$dir/r2/offsite/*/*") as $f) $out[]=substr($f,strlen("$dir/r2/")); return $out; };
    $delete=function (string $k) use ($dir) { unlink("$dir/r2/$k"); };
    $now=strtotime('2026-12-23 03:00 UTC');
    $put('offsite/2026-12-01/old.sqlite.enc',"$dir/a.sqlite");$put('offsite/2026-12-09/keep.sqlite.enc',"$dir/a.sqlite");
    $r=Offsite::run(['shop-prod.sqlite'=>"$dir/a.sqlite",'owner.php'=>"$dir/owner.php"],$key,"$dir/tmp",$put,$list,$delete,$now);
    verify($r['day']==='2026-12-23' && $r['files']===2 && $r['removed']===1,'run summary '.json_encode($r));
    verify(is_file("$dir/r2/offsite/2026-12-23/shop-prod.sqlite.enc") && is_file("$dir/r2/offsite/2026-12-23/manifest.json.enc"),'files and manifest uploaded');
    verify(!is_file("$dir/r2/offsite/2026-12-01/old.sqlite.enc") && is_file("$dir/r2/offsite/2026-12-09/keep.sqlite.enc"),'days older than 14 are removed, newer kept');
    verify(glob("$dir/tmp/*")===[],'no temp files left');
    Offsite::decryptFile("$dir/r2/offsite/2026-12-23/shop-prod.sqlite.enc","$dir/back.sqlite",$key);
    verify(file_get_contents("$dir/back.sqlite")===file_get_contents("$dir/a.sqlite"),'the uploaded store decrypts to the original');
    Offsite::decryptFile("$dir/r2/offsite/2026-12-23/manifest.json.enc","$dir/manifest.json",$key);
    $m=json_decode(file_get_contents("$dir/manifest.json"),true);
    verify($m['files'][0]['sha256']===hash_file('sha256',"$dir/a.sqlite"),'the manifest holds the plaintext digest');
    echo "PASS offsite: chunked AES-256-GCM round trips, tamper/truncate/reorder/wrong key refused, run, manifest, 14-day retention\n";
} finally {
    $rm=function (string $d) use (&$rm) { foreach (scandir($d) as $f) { if ($f==='.'||$f==='..') continue; $p="$d/$f"; is_dir($p) ? $rm($p) : unlink($p); } rmdir($d); };
    $rm($dir);
}
