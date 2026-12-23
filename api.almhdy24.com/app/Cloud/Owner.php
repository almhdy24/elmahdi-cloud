<?php

declare(strict_types=1);
namespace App\Cloud;

use PragmaRX\Google2FA\Google2FA;

final class Owner
{
    private string $cookie;

    public function __construct(private Db $db, private array $auth, private bool $local, private ?string $file = null)
    {
        $this->cookie = $local ? 'ec_preview' : '__Host-ec';
    }

    private function set(string $value, int $expires): void
    {
        setcookie($this->cookie, $value, ['path'=>'/', 'secure'=>!$this->local,
            'httponly'=>true, 'samesite'=>'Strict','expires'=>$expires]);
    }

    /** True for a push-send that starts a new message to anything other than a single installation. */
    public static function pushNeedsPassword(string $action, array $in): bool
    {
        if ($action !== 'push-send' || isset($in['message']) || ($in['dry_run'] ?? false) === true) return false;
        $audience = $in['audience'] ?? null;
        return !(is_array($audience) && ($audience['type'] ?? null) === 'installation');
    }

    public function password(array $in): void
    {
        $password = $in['password'] ?? null;
        Fault::check(is_string($password) && !str_contains($password, "\0") && strlen($password) <= 72 && password_verify($password, $this->auth['hash']), 'credentials', 403);
    }

    /** Re-hash the owner password with the current algorithm after a successful login. Best effort. */
    private function upgradeHash(string $password): void
    {
        if ($this->file === null || !Passwords::needsRehash($this->auth['hash'])) return;
        try {
            $auth = ['hash'=>Passwords::hash($password)]+$this->auth;
            $temp = $this->file.'.'.bin2hex(random_bytes(6)).'.tmp';
            file_put_contents($temp,"<?php\nreturn ".var_export($auth,true).";\n",LOCK_EX);
            chmod($temp,0600);
            if (rename($temp,$this->file)) $this->auth = $auth;
            elseif (is_file($temp)) unlink($temp);
        } catch (\Throwable) {
            // Keep the old hash; it still verifies.
        }
    }

    /** Owner-level events carry no project (pid NULL) and appear in every project's Activity. */
    private function record(string $action): void
    {
        $now = time();
        $this->db->query('INSERT INTO audit(pid,action,created) VALUES(NULL,?,?)', [$action,$now]);
        $this->db->query('DELETE FROM audit WHERE pid IS NULL AND created<?', [$now-90*86400]);
    }

    public function handle(string $action, array $in): ?array
    {
        try {
            $out = $this->dispatch($action,$in);
        } catch (Fault $e) {
            if ($action === 'login' && $e->getCode() === 403) $this->record('owner-login-failed');
            throw $e;
        }
        if (in_array($action,['login','logout','logout-all','disconnect-session'],true)) $this->record('owner-'.$action);
        return $out;
    }

    private function dispatch(string $action, array $in): ?array
    {
        $now = time();
        $digest = hash('sha256', (string)($_COOKIE[$this->cookie] ?? ''));
        if ($action === 'login') {
            $this->password($in);
            $step = $this->db->one('SELECT step FROM owner WHERE id=1')['step'];
            $otp = $in['otp'] ?? '';
            Fault::check(is_string($otp) && preg_match('/^[0-9]{6}$/D', $otp), 'credentials', 403);
            $next = (new Google2FA())->verifyKeyNewer($this->auth['secret'], $otp, $step, 1);
            Fault::check(is_int($next), 'credentials', 403);
            $token = bin2hex(random_bytes(32));
            $remember = ($in['remember'] ?? false) === true;
            $expires = $now + ($remember ? 2592000 : 43200);
            $this->db->atomic(function () use ($next,$digest,$now,$token,$expires,$remember) {
                Fault::check($this->db->query('UPDATE owner SET step=? WHERE id=1 AND step<?', [$next,$next])->rowCount(), 'credentials', 403);
                $this->db->query('DELETE FROM sessions WHERE expires<=? OR digest=?', [$now,$digest]);
                $this->db->query('INSERT INTO sessions VALUES(?,?,?,?,?)',
                    [hash('sha256',$token),$now,$now,$expires,$remember ? 604800 : 3600]);
            });
            $this->set($token, $remember ? $expires : 0);
            $this->upgradeHash((string)$in['password']);
            return ['expires'=>$expires];
        }
        $row = $this->db->one('SELECT * FROM sessions WHERE digest=?', [$digest]);
        Fault::check($row && $row['expires'] > $now && $row['seen'] + $row['idle'] > $now, 'session', 401);
        if ($action==='sessions') {
            $rows=$this->db->rows('SELECT digest,created,seen,expires FROM sessions WHERE expires>? AND seen+idle>CAST(? AS INTEGER) ORDER BY seen DESC LIMIT 50',[$now,$now]);
            foreach ($rows as &$session) {
                $session['current']=hash_equals($digest,$session['digest']);
                $session['id']=hash('sha256',$session['digest']);
                unset($session['digest']);
            }
            return ['sessions'=>$rows];
        }
        if ($action==='disconnect-session') {
            $id=Fault::text($in['id'] ?? '',64);
            foreach ($this->db->rows('SELECT digest FROM sessions WHERE expires>?',[$now]) as $other) {
                if ($other['digest']!==$digest && hash_equals($id,hash('sha256',$other['digest']))) {
                    $this->db->query('DELETE FROM sessions WHERE digest=?',[$other['digest']]);
                    return [];
                }
            }
            throw new Fault('not_found',404);
        }
        if (in_array($action, ['logout','logout-all'], true)) {
            if ($action === 'logout-all') $this->db->query('DELETE FROM sessions');
            else $this->db->query('DELETE FROM sessions WHERE digest=?', [$digest]);
            $this->set('', 1);
            return [];
        }
        if ($row['seen'] < $now-60) $this->db->query('UPDATE sessions SET seen=? WHERE digest=?', [$now,$digest]);
        if (in_array($action, ['issue','rotate','restore','license','license-policy','trial-settings','trial-reset','application','ai-route','connector','email-settings','push-purge','trash','trash-purge','feedback-delete','backup-purge-user','sync-group-delete','sync-link','app-archive','app-restore','app-delete','app-purge','backup-download','provider-test','key-delete'], true)) $this->password($in);
        // A new push to more than one installation is outward facing and cannot be recalled: the password is asked again at send time.
        // Continuing or cancelling a send that was already authorized, a dry run (a count) and a test to one installation stay frictionless.
        if (self::pushNeedsPassword($action, $in)) $this->password($in);
        // Deleting a stored file cannot be undone. Single documents and reversible user changes keep the session-only gate.
        if ($action === 'file' && ($in['op'] ?? '') === 'delete') $this->password($in);
        return null;
    }
}
