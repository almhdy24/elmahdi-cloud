<?php
declare(strict_types=1);
// C15: a fresh clone has no api.almhdy24.com/writable (it is git-ignored); tools/init.php creates it, even when the
// environment already exists and init refuses to overwrite it.
if (PHP_SAPI!=='cli') exit;
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$real=realpath(__DIR__.'/..');
$tmp=sys_get_temp_dir().'/initw'.bin2hex(random_bytes(4));
mkdir($tmp.'/tools',0700,true);mkdir($tmp.'/api.almhdy24.com',0700,true);
copy($real.'/tools/init.php',$tmp.'/tools/init.php');
symlink($real.'/api.almhdy24.com/vendor',$tmp.'/api.almhdy24.com/vendor');
$rm=function (string $d) use (&$rm) { if (!file_exists($d) && !is_link($d)) return; if (is_link($d) || !is_dir($d)) { unlink($d); return; } foreach (scandir($d) as $f) if ($f!=='.' && $f!=='..') $rm("$d/$f"); rmdir($d); };
$run=function () use ($tmp): int { $p=proc_open([PHP_BINARY,$tmp.'/tools/init.php','test','sandbox','Sandbox'],[1=>['pipe','w'],2=>['pipe','w']],$pipes); stream_get_contents($pipes[1]); return proc_close($p); };
try {
    $run();
    foreach (['cache','logs','session','uploads','debugbar'] as $d) verify(is_dir("$tmp/api.almhdy24.com/writable/$d"),'writable/'.$d.' created');
    verify((fileperms("$tmp/api.almhdy24.com/writable/logs")&0077)===0,'private permissions');
    verify(is_file("$tmp/private/test/cloud/owner.php"),'init still prepares the environment');
    $rm("$tmp/api.almhdy24.com/writable");
    $run();   // refuses to overwrite private/test, but the writable folders come back
    verify(is_dir("$tmp/api.almhdy24.com/writable/cache"),'created again on a refused re-run');
    echo "PASS init: writable folders created on a fresh clone\n";
} finally {
    $rm($tmp);
}
