<?php
declare(strict_types=1);
// Log rotation: CodeIgniter writes writable/logs/log-YYYY-MM-DD.log and nothing removed them. Logs::prune keeps 30 days,
// touches only files with that name, never follows a link, and runs at most once a day.
use App\Cloud\Logs;
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$dir=sys_get_temp_dir().'/logs'.bin2hex(random_bytes(4)).'/';mkdir($dir,0700);
$outside=sys_get_temp_dir().'/keep'.bin2hex(random_bytes(4)).'.log';file_put_contents($outside,'x');
try {
    $now=strtotime('2026-12-23 12:00 UTC');
    foreach (['2026-10-01','2026-11-22','2026-11-23','2026-11-24','2026-12-23'] as $d) file_put_contents($dir."log-$d.log",'line');
    foreach (['index.html','notes.log','log-latest.log','.pruned-other'] as $f) file_put_contents($dir.$f,'keep');
    symlink($outside,$dir.'log-2026-01-01.log');   // a link with a log name: never followed, never removed
    $removed=Logs::prune($dir,30,$now);
    $left=array_values(array_filter(scandir($dir),fn($f)=>$f[0]!=='.'));
    verify($removed===2,'two files older than 30 days removed ('.$removed.')');
    verify(!is_file($dir.'log-2026-10-01.log') && !is_file($dir.'log-2026-11-22.log') && is_file($dir.'log-2026-11-23.log') && is_file($dir.'log-2026-12-23.log'),'cut-off at 30 days: '.implode(',',$left));
    verify(is_file($dir.'index.html') && is_file($dir.'notes.log') && is_file($dir.'log-latest.log'),'other files untouched');
    verify(is_link($dir.'log-2026-01-01.log') && is_file($outside),'links are not followed or removed');
    file_put_contents($dir.'log-2026-10-02.log','old');
    verify(Logs::prune($dir,30,$now+3600)===0 && is_file($dir.'log-2026-10-02.log'),'at most once a day');
    verify(Logs::prune($dir,30,$now+86400)===2 && !is_file($dir.'log-2026-11-23.log'),'the next day it runs again (the cut-off moved to Nov 24)');
    verify(Logs::prune(sys_get_temp_dir().'/missing'.bin2hex(random_bytes(4)),30,$now)===0,'a missing folder is fine');
    echo "PASS log prune: 30 days, log-YYYY-MM-DD.log only, no links, once a day\n";
} finally {
    foreach (scandir($dir) as $f) if ($f!=='.' && $f!=='..') unlink($dir.$f);
    rmdir($dir);unlink($outside);
}
