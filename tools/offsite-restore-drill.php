<?php
declare(strict_types=1);
use App\Cloud\Offsite;
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
if ($argc!==2) { fwrite(STDERR,"Usage: php tools/offsite-restore-drill.php <day-folder> < key-file\n"); exit(2); }
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
umask(0077);
ini_set('display_errors','0');
set_error_handler(static function () { throw new RuntimeException('I/O failure'); });
$files=$sqlite=0;
$stage='input';
$tmp=null;
$ok=false;
try {
    $key=Offsite::key(trim((string)fgets(STDIN,256)));
    $folder=realpath($argv[1]);
    if (!$folder || !is_dir($folder)) throw new RuntimeException();
    $dir=sys_get_temp_dir().'/ec-offsite-drill-'.bin2hex(random_bytes(12));
    if (!mkdir($dir,0700)) throw new RuntimeException();
    $tmp=$dir;
    $stage='decrypt';
    $actual=[];
    foreach (new DirectoryIterator($folder) as $item) {
        if ($item->isDot()) continue;
        if ($item->isLink() || !$item->isFile() ||
            !preg_match('/^([A-Za-z0-9_][A-Za-z0-9_.-]{0,119})\.enc$/D',$item->getFilename(),$m)) throw new RuntimeException();
        $name=$m[1];
        // Never use decrypted names as paths or execute owner.php.
        $dest=$tmp.'/'.count($actual);
        $header=file_get_contents($item->getPathname(),false,null,0,8);
        if ($header!==Offsite::MAGIC.pack('N',Offsite::CHUNK)) throw new RuntimeException();
        Offsite::decryptFile($item->getPathname(),$dest,$key);
        $actual[$name]=$dest;
    }
    $stage='manifest';
    $manifest=json_decode(file_get_contents($actual['manifest.json']),true,16,JSON_THROW_ON_ERROR);
    unset($actual['manifest.json']);
    if (!is_array($manifest['files']) || !array_is_list($manifest['files']) || !$manifest['files'] ||
        !isset($actual['owner.php']) || !(isset($actual['control.sqlite']) || isset($actual['console-mysql.jsonl']))) {
        throw new RuntimeException();
    }
    foreach ($manifest['files'] as $row) {
        $stage='digest';
        $name=$row['name'];
        if (!is_string($name) || !isset($actual[$name])) throw new RuntimeException();
        $path=$actual[$name];
        unset($actual[$name]);
        if (filesize($path)!==$row['bytes'] || !hash_equals(hash_file('sha256',$path),$row['sha256'])) throw new RuntimeException();
        if (str_ends_with($name,'.sqlite')) {
            $stage='integrity';
            if (file_get_contents($path,false,null,0,16)!=="SQLite format 3\0") throw new RuntimeException();
            $db=new PDO('sqlite:'.$path);
            $db->exec('PRAGMA query_only=ON; PRAGMA trusted_schema=OFF');
            if ($db->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN)!==['ok']) throw new RuntimeException();
            unset($db);
            $sqlite++;
        }
        $files++;
    }
    $stage='inventory';
    if ($actual) throw new RuntimeException();
    $ok=true;
} catch (Throwable) {
    // Print only fixed stage labels and counts, including for malformed input.
} finally {
    unset($db);
    restore_error_handler();
    if ($tmp!==null) {
        foreach (glob($tmp.'/*') ?: [] as $path) @unlink($path);
        if (!@rmdir($tmp)) { $stage='cleanup'; $ok=false; }
    }
}
echo ($ok?'PASS':'FAIL '.$stage)." files=$files sqlite=$sqlite\n";
exit($ok?0:1);
