<?php
declare(strict_types=1);
// No web installer. Run this in the private API root using the site's PHP version.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
umask(0077);
$failed=false;
function checkSetup(bool $ok,string $name):void {
    global $failed;
    if (!$ok) $failed=true;
    echo ($ok?'PASS ':'FAIL ').$name.PHP_EOL;
}
checkSetup(PHP_VERSION_ID>=80300,'PHP 8.3+');
foreach (['intl','mbstring','fileinfo','pdo_sqlite','openssl'] as $ext) checkSetup(extension_loaded($ext),$ext);
echo (extension_loaded('curl')?'AVAILABLE ':'UNAVAILABLE ').'cURL for remote providers'.PHP_EOL;
echo (defined('CURLOPT_AWS_SIGV4')?'AVAILABLE ':'UNAVAILABLE ').'SigV4 for R2'.PHP_EOL;
echo (function_exists('sodium_crypto_sign_verify_detached')?'AVAILABLE sodium':(extension_loaded('gmp')?'AVAILABLE gmp (slower)':'UNAVAILABLE')).' Ed25519 for the sync relay (sodium or gmp; without either every sync request is refused)'.PHP_EOL;
checkSetup(is_file(__DIR__.'/vendor/autoload.php'),'Composer autoload');
checkSetup(is_file(__DIR__.'/public/.htaccess'),'public rewrite file');
if ($failed) exit(1);
require __DIR__.'/vendor/autoload.php';
// database.default.* in .env selects a MySQL console database (as in production); without it the console uses SQLite (A6).
if (is_file(__DIR__.'/.env')) (new CodeIgniter\Config\DotEnv(__DIR__))->load();
$mysql=App\Cloud\Control::configured();
$dir=__DIR__.'/writable/cloud/';
$owner=$dir.'owner.php';
checkSetup(is_writable($dir) && !is_link($dir),'private writable cloud directory');
if ($mysql) {
    checkSetup(extension_loaded('pdo_mysql'),'pdo_mysql for the MySQL console database');
    checkSetup(is_file($owner),'owner present');
} else {
    checkSetup(is_file($owner) && is_file($dir.'control.sqlite'),'owner and registry present');
}
if ($failed) exit(1);
checkSetup((fileperms($dir)&0077)===0 && (fileperms($owner)&0077)===0,'private directory and owner permissions');
$settings=require $owner;
checkSetup(is_array($settings) && !empty(password_get_info($settings['hash']??'')['algo'])
    && preg_match('/^[A-Z2-7]{32}$/D',$settings['secret']??'')
    && preg_match('/^[0-9a-f]{64}$/D',$settings['sign']??''),'owner configuration');
if ($mysql) {
    // Credentials come from .env and are never printed, not even inside an error message.
    try {
        $dsn=!empty($mysql['socket']) ? 'mysql:unix_socket='.$mysql['socket'].';dbname='.$mysql['database'].';charset=utf8mb4'
            : 'mysql:host='.$mysql['hostname'].';port='.(int)$mysql['port'].';dbname='.$mysql['database'].';charset=utf8mb4';
        $db=new PDO($dsn,$mysql['username'],$mysql['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>5]);
        checkSetup(true,'MySQL console connection');
    } catch (Throwable) {
        checkSetup(false,'MySQL console connection (check database.default.* in .env; details are not printed)');
        exit(1);
    }
    $actual=[];
    foreach ($db->query('SELECT table_name t,column_name c FROM information_schema.columns WHERE table_schema=DATABASE()')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r=array_change_key_case($r,CASE_LOWER);
        $actual[$r['t']][]=$r['c'];
    }
    $missing=App\Cloud\SchemaCheck::missing(App\Cloud\SchemaCheck::expected((string)file_get_contents(__DIR__.'/app/Cloud/control-mysql.sql')),$actual);
    checkSetup($missing===[],'MySQL console schema matches app/Cloud/control-mysql.sql (every migration imported)');
    if ($missing!==[]) echo '     missing: '.implode(', ',array_slice($missing,0,30)).(count($missing)>30?' ...':'').PHP_EOL;
}
try {
    // The data stores are SQLite in both cases.
    $sqlite=$mysql ? new PDO('sqlite::memory:') : new PDO('sqlite:file:'.$dir.'control.sqlite?mode=ro');
    checkSetup(version_compare($sqlite->query('SELECT sqlite_version()')->fetchColumn(),'3.27','>=')
        && (int)$sqlite->query("SELECT json_valid('{}')")->fetchColumn()===1,'SQLite version and JSON');
    if (!$mysql) {
        $db=$sqlite;
        checkSetup($db->query('PRAGMA quick_check')->fetchColumn()==='ok' &&
            !$db->query('PRAGMA foreign_key_check')->fetch(),'registry integrity');
    }
    $ok=true;
    foreach ($db->query('SELECT id,services FROM projects') as $project) {
        $path=$dir.$project['id'].'.sqlite';
        if (!is_file($path) || !is_writable($path) || is_link($path) || (fileperms($path)&0077)) {
            $ok=false;
            continue;
        }
        $store=new PDO('sqlite:file:'.$path.'?mode=ro');
        if ($store->query('PRAGMA quick_check')->fetchColumn()!=='ok' ||
            $store->query('PRAGMA foreign_key_check')->fetch()) $ok=false;
        if (in_array('licenses',json_decode($project['services'],true),true)) {
            foreach (['licenses','installations','license_events'] as $table) $db->query('SELECT 1 FROM '.$table.' LIMIT 0');
        }
    }
    $hasApps=$mysql ? (bool)$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='apps'")->fetchColumn()
        : (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='apps'")->fetchColumn();
    if ($hasApps) {
        foreach ($db->query('SELECT pid,slug FROM apps WHERE share_data=0') as $app) {
            $path=$dir.$app['pid'].'_'.$app['slug'].'.sqlite';
            if (!is_file($path) || !is_writable($path) || is_link($path) || (fileperms($path)&0077)) {
                $ok=false;
                continue;
            }
            $store=new PDO('sqlite:file:'.$path.'?mode=ro');
            if ($store->query('PRAGMA quick_check')->fetchColumn()!=='ok' ||
                $store->query('PRAGMA foreign_key_check')->fetch()) $ok=false;
        }
    }
    checkSetup($ok,'project and app files, permissions and integrity');
    $file=$dir.'check-'.bin2hex(random_bytes(12));
    $first=fopen($file,'x+');
    $second=fopen($file,'r+');
    checkSetup(flock($first,LOCK_EX|LOCK_NB) && !flock($second,LOCK_EX|LOCK_NB),'exclusive file locking');
    fclose($second);
    fclose($first);
    unlink($file);
} catch (Throwable $ex) {
    checkSetup(false,'storage checks');
}
echo "Verify HTTPS, document roots, PHP-FPM permissions, request headers and off-host backups separately.\n";
exit((int)$failed);
