<?php
declare(strict_types=1);
// Encrypted off-host backup to Cloudflare R2 (docs/OFFSITE-BACKUP.md). Run daily as a Plesk Scheduled Task:
//   php /home/almhdy24.com/api.almhdy24.com/offsite-backup.php
// Copies every SQLite file under writable/cloud (VACUUM INTO, consistent while the site runs), the MySQL console database
// (exported as JSON lines) when .env configures one, and owner.php; encrypts each with backup.key; uploads to
// offsite/<YYYY-MM-DD>/ in the bucket; removes days older than 14. Never uploads .env. Prints counts only, never secrets.
// .env: backup.key (base64 of 32 random bytes), backup.r2.account, backup.r2.bucket, backup.r2.key, backup.r2.secret.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
umask(0077);
require __DIR__.'/vendor/autoload.php';
use App\Cloud\{Control,Offsite,SchemaCheck,Operations};
if (is_file(__DIR__.'/.env')) (new CodeIgniter\Config\DotEnv(__DIR__))->load();
$env = static fn(string $k): string => is_string($v = $_ENV[$k] ?? $_SERVER[$k] ?? getenv($k)) ? $v : '';
$root = __DIR__.'/writable/cloud/';
try {
    $key = Offsite::key($env('backup.key'));
    $lock = fopen($root.'offsite.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { echo "Another backup is running.\n"; exit(0); }
    $tmp = rtrim(sys_get_temp_dir(), '/').'/ec-offsite-'.bin2hex(random_bytes(6));
    mkdir($tmp, 0700);
    $files = [];
    // SQLite files: the console (when SQLite), every project and app store, the sync relay database.
    foreach (glob($root.'*.sqlite') ?: [] as $path) {
        if (is_link($path)) continue;
        $copy = $tmp.'/'.basename($path);
        $db = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout=5000');
        $db->prepare('VACUUM INTO ?')->execute([$copy]);
        unset($db);
        $files[basename($path)] = $copy;
    }
    if (($cfg = Control::configured()) !== null) {
        // The MySQL console database as JSON lines: {"table":..,"row":{..}} per row, every table of control-mysql.sql.
        $dsn = !empty($cfg['socket']) ? 'mysql:unix_socket='.$cfg['socket'].';dbname='.$cfg['database'].';charset=utf8mb4'
            : 'mysql:host='.$cfg['hostname'].';port='.(int)$cfg['port'].';dbname='.$cfg['database'].';charset=utf8mb4';
        $my = new PDO($dsn, $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            (class_exists('Pdo\\Mysql') ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY) => false]);
        $out = fopen($tmp.'/console-mysql.jsonl', 'xb');
        $present = array_flip(array_map('strtolower', $my->query('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchAll(PDO::FETCH_COLUMN)));
        foreach (array_keys(SchemaCheck::expected((string)file_get_contents(__DIR__.'/app/Cloud/control-mysql.sql'))) as $table) {
            if (!isset($present[strtolower($table)])) continue;
            $rows = $my->query('SELECT * FROM `'.$table.'`', PDO::FETCH_ASSOC);
            foreach ($rows as $row) fwrite($out, json_encode(['table' => $table, 'row' => $row], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
            $rows->closeCursor();
        }
        fclose($out);
        $files['console-mysql.jsonl'] = $tmp.'/console-mysql.jsonl';
    }
    if (is_file($root.'owner.php')) $files['owner.php'] = $root.'owner.php';
    $fake = getenv('EC_OFFSITE_DIR');   // tests only: a local folder instead of R2
    if (is_string($fake) && $fake !== '') {
        $put = function (string $k, string $f) use ($fake) { @mkdir(dirname("$fake/$k"), 0700, true); copy($f, "$fake/$k"); };
        $list = fn(string $p) => array_map(fn($f) => substr($f, strlen("$fake/")), glob("$fake/offsite/*/*") ?: []);
        $delete = function (string $k) use ($fake) { unlink("$fake/$k"); };
    } else {
        $account = $env('backup.r2.account');
        $bucket = $env('backup.r2.bucket');
        $auth = $env('backup.r2.key').':'.$env('backup.r2.secret');
        if (!preg_match('/^[a-f0-9]{32}$/D', $account) || !preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', $bucket) || strlen($auth) < 3) {
            throw new RuntimeException('backup.r2.* is missing or invalid in .env');
        }
        $r2 = function (string $method, string $path, ?string $file = null) use ($account, $bucket, $auth): string {
            $c = curl_init('https://'.$account.'.r2.cloudflarestorage.com/'.$bucket.'/'.$path);
            $opts = [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CUSTOMREQUEST => $method, CURLOPT_AWS_SIGV4 => 'aws:amz:auto:s3', CURLOPT_USERPWD => $auth, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 900,
                CURLOPT_HTTPHEADER => ['x-amz-content-sha256: '.($file ? hash_file('sha256', $file) : hash('sha256', ''))]];
            $in = null;
            if ($file !== null) { $in = fopen($file, 'rb'); $opts += [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $in, CURLOPT_INFILESIZE => filesize($file)]; }
            curl_setopt_array($c, $opts);
            $body = curl_exec($c);
            $status = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            if ($in) fclose($in);
            if (!is_string($body) || $status < 200 || $status >= 300) throw new RuntimeException("R2 $method answered $status");
            return $body;
        };
        $put = fn(string $k, string $f) => $r2('PUT', $k, $f);
        $delete = fn(string $k) => $r2('DELETE', $k);
        $list = function (string $prefix) use ($r2): array {
            $keys = [];
            $token = '';
            do {
                $xml = $r2('GET', '?list-type=2&prefix='.rawurlencode($prefix).($token !== '' ? '&continuation-token='.rawurlencode($token) : ''));
                preg_match_all('~<Key>([^<]+)</Key>~', $xml, $m);
                foreach ($m[1] as $k) $keys[] = html_entity_decode($k, ENT_XML1);
                $token = preg_match('~<IsTruncated>true</IsTruncated>~', $xml) && preg_match('~<NextContinuationToken>([^<]+)</NextContinuationToken>~', $xml, $t) ? html_entity_decode($t[1], ENT_XML1) : '';
            } while ($token !== '');
            return $keys;
        };
    }
    $r = Offsite::run($files, $key, $tmp, $put, $list, $delete);
    echo "day: {$r['day']}\nfiles: {$r['files']}\nencrypted bytes: {$r['bytes']}\nold files removed: {$r['removed']}\n";
    Operations::job($root,'offsite_backup',true,['files'=>$r['files'],'bytes'=>$r['bytes'],'removed'=>$r['removed']]);
    $status = 0;
} catch (Throwable $e) {
    // The message names what failed; it never holds credentials (the key and R2 secret are not part of any message).
    // A database error can name the user and host, so only its kind is printed.
    echo 'FAIL '.($e instanceof App\Cloud\Fault ? $e->getMessage() : ($e instanceof PDOException ? 'database error (details not printed)' : get_class($e).': '.$e->getMessage()))."\n";
    $status = 1;
    try { Operations::job($root,'offsite_backup',false); } catch (Throwable) {}
} finally {
    if (isset($tmp) && is_dir($tmp)) { foreach (glob($tmp.'/*') ?: [] as $f) unlink($f); rmdir($tmp); }
}
exit($status);
