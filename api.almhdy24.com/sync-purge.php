<?php
declare(strict_types=1);
// Sync relay maintenance (docs/SYNC_RELAY.md "Purge"). Optional: the relay already runs the same bounded purge itself at most
// every 15 minutes while devices use it. A Plesk Scheduled Task makes it independent of traffic:
//   php /home/almhdy24.com/api.almhdy24.com/sync-purge.php        (daily is enough; safe to run any number of times)
// Removes batches past retention (raising the floor), expired pairing slots and request nonces, abandoned snapshot uploads,
// groups of apps that no longer exist, usage rows older than 90 days, then gives freed space back to the disk.
// Prints counts only. Never deletes groups when the console database cannot be read.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
umask(0077);
require __DIR__.'/vendor/autoload.php';
if (is_file(__DIR__.'/.env')) (new CodeIgniter\Config\DotEnv(__DIR__))->load();   // database.default.* for a MySQL console database
$root = __DIR__.'/writable/cloud/';
use App\Cloud\{Control,Operations,SyncDb,SyncRelay};
try {
    $lock=fopen($root.'sync-purge.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) { echo "Purge busy.\n"; exit(1); }
    $done=[];
    if (is_file($root.SyncDb::FILE)) {
        $control=Control::open($root);
        $sync=SyncDb::open($root);
        $done=SyncRelay::purge($sync,(int)floor(microtime(true)*1000),
            fn(string $pid,string $app)=>(bool)$control->one('SELECT 1 FROM apps WHERE pid=? AND slug=?',[$pid,$app]),5000);
        if ($sync->check()!=='ok') throw new RuntimeException('integrity');
        echo "integrity: ok\n";
    } else echo "No sync data yet.\n";
    Operations::job($root,'sync_purge',true,$done);
    foreach ($done as $k=>$n) echo $k.': '.$n.PHP_EOL;
} catch (Throwable $e) {
    try { Operations::job($root,'sync_purge',false); } catch (Throwable) {}
    echo "FAIL sync purge\n";
    exit(1);
}
