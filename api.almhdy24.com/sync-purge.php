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
if (!is_file($root.App\Cloud\SyncDb::FILE)) { echo "No sync data yet.\n"; exit(0); }
$control = App\Cloud\Control::open($root);
$sync = App\Cloud\SyncDb::open($root);
$now = (int)floor(microtime(true) * 1000);
$total = [];
// Bounded rounds: a large backlog is worked off in several passes of the same idempotent routine.
for ($round = 0; $round < 20; $round++) {
    $done = App\Cloud\SyncRelay::purge($sync, $now, fn(string $pid, string $app) => (bool)$control->one('SELECT 1 FROM apps WHERE pid=? AND slug=?', [$pid, $app]), 5000);
    foreach ($done as $k => $n) $total[$k] = ($total[$k] ?? 0) + $n;
    if ($done['entries'] < 5000) break;
}
foreach ($total as $k => $n) echo $k.': '.$n.PHP_EOL;
echo 'integrity: '.$sync->check().PHP_EOL;
