<?php
declare(strict_types=1);
// Fills the throwaway `test` installation (private/test/cloud, made by `php tools/init.php test sandbox Sandbox`) with realistic
// data so console screenshots show populated pages: services, two apps, labelled keys, a published config, usage, events, a
// crash and a backup. CI only (.github/workflows/ui-shots.yml). Never point it at real data.
use App\Cloud\{Control,Crashes,Meter,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI !== 'cli') exit(1);
$root = __DIR__.'/../private/test/cloud/';
if (!is_file($root.'owner.php')) { fwrite(STDERR, "Run php tools/init.php test sandbox Sandbox first.\n"); exit(1); }
$auth = require $root.'owner.php';
$control = Control::open($root);
$projects = new Projects($control, $root, $auth['sign']);
$first = $control->one('SELECT project,env FROM projects ORDER BY rowid LIMIT 1');
$base = ['project' => $first['project'], 'env' => $first['env']];
$v = fn() => $base + ['version' => $projects->find($base['project'], $base['env'])['version']];
$projects->handle('settings', $v() + ['name' => 'Sandbox', 'enabled' => true, 'quota' => 20, 'services' => ['config', 'auth', 'database', 'storage', 'licenses']]);
$app = ['edit' => false, 'origin' => '', 'enabled' => true, 'storage_mb' => 10, 'ai_daily' => 0, 'ai_budget' => 0, 'mail_daily' => 0, 'share_auth' => false, 'share_data' => false];
$projects->handle('application', $v() + $app + ['app' => 'reader', 'name' => 'Reader', 'platform' => 'android', 'client' => 'com.example.reader',
    'daily' => 10000, 'scopes' => ['config.read', 'flags.read', 'licenses.use', 'events.write', 'crash.write', 'auth.start', 'documents.read', 'documents.write']]);
$projects->handle('application', $v() + $app + ['app' => 'desktop', 'name' => 'Reader for Windows', 'platform' => 'windows', 'client' => 'reader-windows',
    'daily' => 0, 'scopes' => ['config.read', 'licenses.use']]);
$projects->handle('issue', $v() + ['app' => 'reader', 'kind' => 'public', 'scopes' => ['config.read', 'licenses.use'], 'label' => 'Official 1.6.2']);
$projects->handle('issue', $v() + ['app' => 'reader', 'kind' => 'public', 'scopes' => ['config.read'], 'label' => 'Testing']);
$projects->handle('draft', $v() + ['draft' => [['key' => 'welcome_text', 'type' => 'string', 'default' => 'Welcome', 'rules' => []],
    ['key' => 'new_reader', 'type' => 'boolean', 'default' => false, 'rules' => []]]]);
$projects->handle('publish', $v() + ['reason' => 'First release']);
$p = $projects->find($base['project'], $base['env']);
$reader = $projects->platform()->app($p['id'], 'reader');
$day = gmdate('Y-m-d');
foreach (['requests' => 6400, 'requests.core' => 2100, 'event.app_open' => 3100, 'event.purchase' => 42] as $metric => $n) {
    $control->query('INSERT INTO usage_daily(pid,app,day,metric,count,units_in,units_out,cost,failures) VALUES(?,?,?,?,?,0,0,0,0)', [$p['id'], 'reader', $day, $metric, $n]);
}
(new Crashes($control))->report($reader, ['message' => 'Null check operator used on a null value', 'stack' => "reader.dart:120\nlibrary.dart:44", 'version' => '1.6.2']);
$projects->handle('backup', $v());
echo "Seeded ".$base['project'].'/'.$base['env']." with 2 apps, 2 labelled keys, a published config, usage, events, a crash and a backup.\n";
