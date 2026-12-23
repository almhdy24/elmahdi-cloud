<?php
declare(strict_types=1);
// Break-glass recovery for the owner (docs/RECOVERY.md). Needs file access to the server (Plesk File Manager's terminal, a Scheduled Task
// that runs this script, or SSH), which is already full control, so it does not weaken the sign-in. It keeps the signing secret ("sign"),
// so every license seat, trial and provider credential keeps working. New credentials are printed once to the terminal and stored nowhere else.
//
//   php tools/recover-owner.php <path to writable/cloud/> --yes [--password-only | --totp-only]
//
// What it does: new random owner password and/or new authenticator seed, ends every owner session (SQLite control database; on MySQL it
// prints the one SQL line to run), clears the rate-limit counters, writes owner.php atomically (mode 0640).
use App\Cloud\{Control,Passwords};
use PragmaRX\Google2FA\Google2FA;

require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI !== 'cli') exit(1);
$args = array_slice($argv, 1);
$flags = array_values(array_filter($args, fn($a) => str_starts_with($a, '--')));
$paths = array_values(array_filter($args, fn($a) => !str_starts_with($a, '--')));
$root = rtrim($paths[0] ?? '', '/').'/';
if ($root === '/' || !is_file($root.'owner.php')) { fwrite(STDERR, "Give the folder that holds owner.php (writable/cloud/).\n"); exit(1); }
// The API's .env (two levels above writable/cloud/) says whether the console database is MySQL, as on production.
$api = dirname(rtrim($root, '/'), 2);
if (is_file($api.'/.env')) (new CodeIgniter\Config\DotEnv($api))->load();
if (!in_array('--yes', $flags, true)) { fwrite(STDERR, "This replaces the owner password and/or authenticator seed and ends every session. Run again with --yes.\n"); exit(1); }
$only = in_array('--password-only', $flags, true) ? 'password' : (in_array('--totp-only', $flags, true) ? 'totp' : '');
$auth = require $root.'owner.php';
if (!is_array($auth) || !isset($auth['hash'], $auth['secret'], $auth['sign']) || !is_string($auth['sign']) || $auth['sign'] === '') { fwrite(STDERR, "owner.php is not in the expected shape; nothing changed.\n"); exit(1); }
$new = $auth;
$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
$password = null;
if ($only !== 'totp') {
    $password = ''; for ($i = 0; $i < 28; $i++) $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    $new['hash'] = Passwords::hash($password);
}
if ($only !== 'password') $new['secret'] = (new Google2FA())->generateSecretKey(32);
$temp = $root.'owner.php.'.bin2hex(random_bytes(6)).'.tmp';
file_put_contents($temp, "<?php\nreturn ".var_export($new, true).";\n", LOCK_EX);
chmod($temp, 0640);
if (!rename($temp, $root.'owner.php')) { @unlink($temp); fwrite(STDERR, "Could not write owner.php; nothing changed.\n"); exit(1); }
foreach (glob($root.'rate-*') ?: [] as $f) @unlink($f);
$sessions = 'ended';
if (Control::configured()) {
    $sessions = "not done: the control database is MySQL. Run in phpMyAdmin:  DELETE FROM sessions;  UPDATE owner SET step=-1;";
} else {
    try { $db = Control::open($root); $db->query('DELETE FROM sessions'); $db->query('UPDATE owner SET step=-1 WHERE id=1'); }
    catch (Throwable) { $sessions = 'not done: could not open control.sqlite'; }
}
echo "Owner recovery done. Signing secret kept. Sessions: $sessions. Rate-limit counters cleared.\n";
if ($password !== null) echo "New owner password: $password\n";
if ($only !== 'password') echo "New authenticator key (TOTP, SHA1, 6 digits, 30 s): {$new['secret']}\n";
echo "Write these down now; they are not stored anywhere else. Sign in, then change nothing else.\n";
