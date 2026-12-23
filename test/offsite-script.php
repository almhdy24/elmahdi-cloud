<?php
declare(strict_types=1);
// Feature 3 end to end: offsite-backup.php on a throw-away tree with a local folder instead of R2 (EC_OFFSITE_DIR), then
// tools/offsite-decrypt.php with the key on standard input. Nothing leaves the machine.
use App\Cloud\{Control,Passwords,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$api=realpath(__DIR__.'/../api.almhdy24.com');
$tmp=sys_get_temp_dir().'/offs'.bin2hex(random_bytes(4));
$tree="$tmp/api";$r2="$tmp/r2";
mkdir("$tree/writable/cloud",0700,true);mkdir($r2,0700);
copy("$api/offsite-backup.php","$tree/offsite-backup.php");
symlink("$api/vendor","$tree/vendor");symlink("$api/app","$tree/app");
$root="$tree/writable/cloud/";
$key=base64_encode(random_bytes(32));
file_put_contents($root.'owner.php',"<?php\nreturn ".var_export(['hash'=>Passwords::hash('pw'),'secret'=>str_repeat('A',32),'sign'=>bin2hex(random_bytes(32))],true).";\n");
$control=Control::init($root.'control.sqlite');
(new Projects($control,$root))->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
$pid=$control->one('SELECT id FROM projects')['id'];
unset($control);
$mysql=Control::configured()!==null;
$pass=[];
foreach (['database.default.hostname','database.default.database','database.default.username','database.default.password','database.default.port'] as $k) if (getenv($k)!==false) $pass[$k]=getenv($k);
$run=function (array $env) use ($tree,$pass): array {
    $p=proc_open([PHP_BINARY,"$tree/offsite-backup.php"],[1=>['pipe','w'],2=>['pipe','w']],$pipes,$tree,$env+$pass+['PATH'=>getenv('PATH')]);
    $out=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    return [proc_close($p),$out];
};
try {
    [$code,$out]=$run(['EC_OFFSITE_DIR'=>$r2]);
    verify($code===1 && str_contains($out,'FAIL backup_key_missing'),'no key, no backup: '.$out);
    file_put_contents("$tree/.env","backup.key = $key\n");
    [$code,$out]=$run(['EC_OFFSITE_DIR'=>$r2]);
    verify($code===0 && str_contains($out,'files: 3'),'backup run: '.$out);
    verify(!str_contains($out,$key),'the key is never printed');
    $job=App\Cloud\Operations::report($root)['jobs']['offsite_backup'];
    verify(!$job['failed'] && !$job['stale'] && $job['result']['files']===3,'fresh backup');
    $day=gmdate('Y-m-d');
    $names=array_map('basename',glob("$r2/offsite/$day/*"));sort($names);
    $want=$mysql ? [$pid.'.sqlite.enc','console-mysql.jsonl.enc','manifest.json.enc','owner.php.enc'] : [$pid.'.sqlite.enc','control.sqlite.enc','manifest.json.enc','owner.php.enc'];
    sort($want);
    verify($names===$want,'uploaded: '.implode(', ',$names));
    foreach (glob("$r2/offsite/$day/*") as $f) verify(!str_contains(file_get_contents($f),'SQLite format') && !str_contains(file_get_contents($f),'<?php'),'encrypted: '.basename($f));
    // Decrypt with the tool, the key on standard input.
    $console=$mysql?'console-mysql.jsonl':'control.sqlite';
    $tool=function (string $name,array $args,string $secret): array {
        $p=proc_open([PHP_BINARY,__DIR__."/../tools/$name.php",...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        fwrite($pipes[0],$secret."\n");fclose($pipes[0]);
        $out=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        verify(!str_contains($out,$secret),'key leaked');
        return [proc_close($p),$out];
    };
    $folder="$r2/offsite/$day";
    verify($tool('offsite-decrypt',["$folder/$console.enc","$tmp/$console"],$key)[0]===0,'decrypt tool');
    $drill=fn($k)=>$tool('offsite-restore-drill',[$folder],$k);
    [$rc,$out]=$drill($key);
    verify($rc===0 && str_contains($out,'PASS') && str_contains($out,'files=3'),'restore drill');
    verify($drill(base64_encode(random_bytes(32)))[0]===1,'wrong key');
    rename("$folder/owner.php.enc","$tmp/owner.enc");
    verify($drill($key)[0]===1,'missing owner');
    copy("$folder/$pid.sqlite.enc","$folder/owner.php.enc");
    verify($drill($key)[0]===1,'authentic ciphertext with wrong digest');
    rename("$tmp/owner.enc","$folder/owner.php.enc");
    file_put_contents("$tmp/damaged","SQLite format 3\0".str_repeat('x',4080));
    App\Cloud\Offsite::run(['broken.sqlite'=>"$tmp/damaged",'owner.php'=>$root.'owner.php',$console=>"$tmp/$console"],
        base64_decode($key),$tmp,fn($name,$path)=>copy($path,"$r2/$name"),fn()=>[],fn()=>null);
    unlink("$folder/$pid.sqlite.enc");
    [$rc,$out]=$drill($key);
    verify($rc===1 && str_contains($out,'integrity'),'matching digest but corrupt SQLite');
    if ($mysql) verify(str_contains(file_get_contents("$tmp/console-mysql.jsonl"),'"table":"projects"') && str_contains(file_get_contents("$tmp/console-mysql.jsonl"),'"project":"shop"'),'the decrypted MySQL export holds the project');
    else { $back=new PDO('sqlite:'.$tmp.'/control.sqlite'); verify($back->query("SELECT project FROM projects")->fetchColumn()==='shop','the decrypted console database holds the project'); }
    verify(glob(sys_get_temp_dir().'/ec-offsite-*')===[] ,'no plaintext copies left in the temp folder');
    echo "PASS offsite script: refuses without a key, uploads every store, the console and owner.php encrypted, never .env, decrypt and restore drill including integrity failures\n";
} finally {
    $rm=function (string $d) use (&$rm) { foreach (scandir($d) as $f) { if ($f==='.'||$f==='..') continue; $p="$d/$f"; is_dir($p)&&!is_link($p) ? $rm($p) : unlink($p); } rmdir($d); };
    $rm($tmp);
}
