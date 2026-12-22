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
$dir=__DIR__.'/writable/cloud/';
$owner=$dir.'owner.php';
checkSetup(is_writable($dir) && !is_link($dir),'private writable cloud directory');
checkSetup(is_file($owner) && is_file($dir.'control.sqlite'),'owner and registry present');
if ($failed) exit(1);
checkSetup((fileperms($dir)&0077)===0 && (fileperms($owner)&0077)===0,'private directory and owner permissions');
$settings=require $owner;
checkSetup(is_array($settings) && !empty(password_get_info($settings['hash']??'')['algo'])
    && preg_match('/^[A-Z2-7]{32}$/D',$settings['secret']??'')
    && preg_match('/^[0-9a-f]{64}$/D',$settings['sign']??''),'owner configuration');
try {
    $db=new PDO('sqlite:file:'.$dir.'control.sqlite?mode=ro');
    checkSetup(version_compare($db->query('SELECT sqlite_version()')->fetchColumn(),'3.27','>=')
        && (int)$db->query("SELECT json_valid('{}')")->fetchColumn()===1,'SQLite version and JSON');
    checkSetup($db->query('PRAGMA quick_check')->fetchColumn()==='ok' &&
        !$db->query('PRAGMA foreign_key_check')->fetch(),'registry integrity');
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
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='apps'")->fetchColumn()) {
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
