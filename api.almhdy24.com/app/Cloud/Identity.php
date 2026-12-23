<?php

declare(strict_types=1);
namespace App\Cloud;

final class Identity
{
    private static function password(array $in): string
    {
        $pw=$in['password'] ?? null;
        Fault::check(is_string($pw) && strlen($pw)>=10 && strlen($pw)<=72 && !str_contains($pw,"\0"),'invalid_password');
        return $pw;
    }

    public static function subject(Store $db,string $token): string
    {
        $row=$db->one('SELECT subject FROM tokens JOIN users ON subject=users.id WHERE access=? AND expires>? AND active=1',
            [hash('sha256',$token),time()]);
        Fault::check($row,'unauthorized',401);
        return $row['subject'];
    }

    private static function issue(Store $db,string $id,string $device): array
    {
        $access=bin2hex(random_bytes(32));
        $refresh=bin2hex(random_bytes(32));
        $now=time();
        $db->query('DELETE FROM tokens WHERE until_at<=?',[$now]);
        Fault::check($db->one('SELECT active FROM users WHERE id=?',[$id])['active'] ?? false,'unauthorized',401);
        $db->query('DELETE FROM tokens WHERE subject=? AND id NOT IN (SELECT id FROM tokens WHERE subject=? ORDER BY until_at DESC LIMIT 7)',[$id,$id]);
        $db->query('INSERT INTO tokens VALUES(?,?,?,?,?,?,?)',
            [hash('sha256',$access),hash('sha256',$refresh),$id,$now+900,$now+2592000,$device,bin2hex(random_bytes(10))]);
        return ['access'=>$access,'refresh'=>$refresh,'expires'=>$now+900,'id'=>$id];
    }

    public static function handle(Store $db,string $op,array $in,string $token,?callable $mailer=null): array
    {
        $device=Fault::text($in['device'] ?? '',80,true);
        if (in_array($op,['register','login','request-reset','request-verification'],true)) {
            $email=strtolower(Fault::text($in['email'] ?? '',254));
            Fault::check(filter_var($email,FILTER_VALIDATE_EMAIL),'invalid_email');
            $user=$db->one('SELECT * FROM users WHERE email=?',[$email]);
            if ($op==='register') {
                $hash=Passwords::hash(self::password($in));
                return $db->atomic(function () use ($db,$email,$hash,$in,$device) {
                    $id=bin2hex(random_bytes(16));
                    Fault::check($db->query('INSERT OR IGNORE INTO users(id,email,name,password,created) VALUES(?,?,?,?,?)',
                        [$id,$email,Fault::text($in['name'] ?? '',80,true),$hash,time()])->rowCount(),'duplicate',409);
                    return self::issue($db,$id,$device);
                });
            }
            if ($op==='login') {
                $pw=self::password($in);
                if (!$user) Passwords::decoy($pw);
                Fault::check($user && $user['active'] && password_verify($pw,$user['password']),'credentials',401);
                return $db->atomic(function () use ($db,$user,$device,$pw) {
                    Fault::check($db->one('SELECT id FROM users WHERE id=? AND password=?',[$user['id'],$user['password']]),'credentials',401);
                    if (Passwords::needsRehash($user['password'])) {
                        $db->query('UPDATE users SET password=? WHERE id=? AND password=?',[Passwords::hash($pw),$user['id'],$user['password']]);
                    }
                    return self::issue($db,$user['id'],$device);
                });
            }
            Fault::check($mailer!==null,'mail_not_configured',503);
            if ($user && $user['active']) {
                $purpose=$op==='request-reset'?'reset':'verify';
                $code=bin2hex(random_bytes(20));
                $db->query('INSERT OR REPLACE INTO challenges VALUES(?,?,?,?)',[hash('sha256',$code),$user['id'],$purpose,time()+900]);
                try {
                    $mailer($email,$purpose,$code);
                } catch (\Throwable) {
                    $db->query('DELETE FROM challenges WHERE digest=?',[hash('sha256',$code)]);
                    log_message('error','Transactional challenge delivery failed');
                }
            }
            return [];
        }
        if ($op==='reset' || $op==='verify') {
            $digest=hash('sha256',Fault::text($in['code'] ?? '',40));
            Fault::check($db->one('SELECT 1 FROM challenges WHERE digest=? AND purpose=? AND expires>?',[$digest,$op,time()]),'invalid_code',403);
            $hash=$op==='reset'?Passwords::hash(self::password($in)):null;
            return $db->atomic(function () use ($db,$op,$digest,$hash) {
                $row=$db->one('SELECT subject FROM challenges WHERE digest=? AND purpose=? AND expires>?',[$digest,$op,time()]);
                Fault::check($row,'invalid_code',403);
                $db->query('DELETE FROM challenges WHERE digest=?',[$digest]);
                if ($op==='verify') $db->query('UPDATE users SET verified=1 WHERE id=?',[$row['subject']]);
                else {
                    $db->query('UPDATE users SET password=? WHERE id=?',[$hash,$row['subject']]);
                    $db->query('DELETE FROM tokens WHERE subject=?',[$row['subject']]);
                    self::forget($db,$row['subject']);
                }
                return [];
            });
        }
        if ($op==='refresh') {
            $digest=hash('sha256',Fault::text($in['refresh'] ?? '',64));
            // Forward-only and idempotent: older databases gain the table on first use.
            $db->query('CREATE TABLE IF NOT EXISTS used_refresh(digest TEXT PRIMARY KEY,subject TEXT NOT NULL,used INTEGER NOT NULL,until_at INTEGER NOT NULL)');
            // B3: which pair a spent token was exchanged for, so a late retry can be told from theft. Older stores gain the column.
            if (!$db->hasColumn('used_refresh','replaced_by')) $db->query('ALTER TABLE used_refresh ADD COLUMN replaced_by TEXT');
            $result=$db->atomic(function () use ($db,$digest) {
                $now=time();
                $db->query('DELETE FROM used_refresh WHERE until_at<=?',[$now]);
                $row=$db->one('SELECT subject,device,until_at FROM tokens WHERE refresh=? AND until_at>?',[$digest,$now]);
                if (!$row) {
                    $old=$db->one('SELECT subject,used,replaced_by FROM used_refresh WHERE digest=?',[$digest]);
                    if (!$old) return null;
                    $next=$old['replaced_by']!==null ? $db->one('SELECT subject,device,until_at FROM tokens WHERE refresh=?',[$old['replaced_by']]) : null;
                    // Within 30 s two requests may be refreshing at once and both replies are in use: answer with one more pair.
                    if ($old['used']>=$now-30) return self::issue($db,$old['subject'],(string)($next['device'] ?? ''));
                    if ($next!==null) {
                        // The pair this token was exchanged for was never refreshed: the reply was lost (or two requests raced).
                        // Replace that unused pair, keep the device name, and remember the new one for a further retry.
                        $db->query('DELETE FROM tokens WHERE refresh=?',[$old['replaced_by']]);
                        $pair=self::issue($db,$old['subject'],(string)$next['device']);
                        $db->query('UPDATE used_refresh SET used=?,replaced_by=? WHERE digest=?',[$now,hash('sha256',$pair['refresh']),$digest]);
                        return $pair;
                    }
                    // Both the old token and its replacement were used: the token was copied. Every session of the person ends.
                    $db->query('DELETE FROM tokens WHERE subject=?',[$old['subject']]);
                    return 'refresh_reuse';
                }
                $db->query('DELETE FROM tokens WHERE refresh=?',[$digest]);
                $pair=self::issue($db,$row['subject'],$row['device']);
                $db->query('INSERT OR REPLACE INTO used_refresh(digest,subject,used,until_at,replaced_by) VALUES(?,?,?,?,?)',[$digest,$row['subject'],$now,$row['until_at'],hash('sha256',$pair['refresh'])]);
                return $pair;
            });
            if (!is_array($result)) throw new Fault($result ?? 'unauthorized',401);
            return $result;
        }
        $id=self::subject($db,$token);
        switch ($op) {
            case 'me': return ['user'=>$db->one('SELECT id,email,name,verified FROM users WHERE id=?',[$id])];
            case 'profile':$db->query('UPDATE users SET name=? WHERE id=?',[Fault::text($in['name'] ?? '',80),$id]);break;
            case 'sessions':return ['sessions'=>$db->rows('SELECT id,device,until_at FROM tokens WHERE subject=? AND until_at>?',[$id,time()])];
            case 'revoke':
                $sid=Fault::text($in['id'] ?? '',20);
                self::forgetSession($db,$id,$db->one('SELECT refresh FROM tokens WHERE subject=? AND id=?',[$id,$sid])['refresh'] ?? null);
                $db->query('DELETE FROM tokens WHERE subject=? AND id=?',[$id,$sid]);break;
            case 'logout':
                self::forgetSession($db,$id,$db->one('SELECT refresh FROM tokens WHERE access=?',[hash('sha256',$token)])['refresh'] ?? null);
                $db->query('DELETE FROM tokens WHERE access=?',[hash('sha256',$token)]);break;
            case 'logout-all':$db->query('DELETE FROM tokens WHERE subject=?',[$id]);self::forget($db,$id);break;
            default: throw new Fault('unknown_action',404);
        }
        return [];
    }

    /**
     * Permanent self-service deletion. The password is re-checked, then the person's documents and local files go
     * first, and the account last, so an interrupted request can simply be repeated.
     * `$purge` receives the person's id and removes their R2 objects, queueing any that fail. If it throws the account stays.
     */
    public static function delete(Store $auth,Store $data,string $token,array $in,?callable $purge=null): array
    {
        $id=self::subject($auth,$token);
        $user=$auth->one('SELECT password FROM users WHERE id=?',[$id]);
        Fault::check($user && password_verify(self::password($in),$user['password']),'credentials',401);
        $data->atomic(function () use ($data,$id) {
            $data->query('DELETE FROM documents WHERE subject=?',[$id]);
            $data->query('DELETE FROM files WHERE subject=?',[$id]);
            $data->query('DELETE FROM files WHERE subject=?',['bk:'.$id]);
        });
        if ($purge) $purge($id);
        $auth->atomic(function () use ($auth,$id) {
            $auth->query('DELETE FROM tokens WHERE subject=?',[$id]);
            self::forget($auth,$id);
            $auth->query('DELETE FROM challenges WHERE subject=?',[$id]);
            $auth->query('DELETE FROM users WHERE id=?',[$id]);
        });
        return [];
    }

    public static function manage(Store $db,array $in): void
    {
        $db->atomic(function () use ($db,$in) {
            $id=Fault::text($in['id'] ?? '',32);
            $op=$in['op'] ?? '';
            Fault::check(in_array($op,['enable','disable','disconnect'],true));
            if ($op!=='disconnect') Fault::check($db->query('UPDATE users SET active=? WHERE id=?',[(int)($op==='enable'),$id])->rowCount(),'not_found',404);
            $db->query('DELETE FROM tokens WHERE subject=?',[$id]);
            self::forget($db,$id);
            $db->query('DELETE FROM challenges WHERE subject=?',[$id]);
        });
    }

    /** C11: spent refresh tokens must not reopen sessions that were ended on purpose (logout-all, reset, suspend, delete). */
    private static function forget(Store $db,string $subject): void
    {
        if ($db->has('table','used_refresh')) $db->query('DELETE FROM used_refresh WHERE subject=?',[$subject]);
    }

    /** C11 for one session (logout, revoke): forget the spent tokens that were exchanged for it. */
    private static function forgetSession(Store $db,string $subject,?string $refresh): void
    {
        if ($refresh!==null && $db->has('table','used_refresh') && $db->hasColumn('used_refresh','replaced_by'))
            $db->query('DELETE FROM used_refresh WHERE subject=? AND replaced_by=?',[$subject,$refresh]);
    }
}
