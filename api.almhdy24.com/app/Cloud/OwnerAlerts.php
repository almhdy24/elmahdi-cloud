<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Email to the owner when an app starts refusing requests (review feature 2): on the first `daily_limit` of the day, and
 * when `too_many` reaches TOO_MANY a day. At most once per app, code and UTC day. Sent through the project's Resend
 * provider, or SMTP from .env, independent of the app's own email settings and quotas. Never fails the request it rides on.
 * Table `owner_alerts` (name, value, created): `email` is the address; `sent:<pid>/<app>/<day>/<code>` marks a sent alert.
 */
final class OwnerAlerts
{
    public const TOO_MANY = 500;
    /** Tests only: replaces the transport. */
    public static ?EmailAdapter $adapter = null;
    public static ?string $from = null;

    public function __construct(private Db $db, private string $secret, private ?ProviderHttp $http = null) {}

    public static function ready(Db $db): bool
    {
        if ($db instanceof Store) $db->query('CREATE TABLE IF NOT EXISTS owner_alerts(name TEXT PRIMARY KEY,value TEXT NOT NULL,created INTEGER NOT NULL)');
        return $db->has('table', 'owner_alerts');
    }

    public function email(): string
    {
        if (!$this->db->has('table', 'owner_alerts')) return '';
        return (string)($this->db->one("SELECT value FROM owner_alerts WHERE name='email'")['value'] ?? '');
    }

    /** Owner action `alert-settings` {email}: an empty address turns alerts off. */
    public function save(array $in): array
    {
        $email = strtolower(Fault::text($in['email'] ?? '', 254, true));
        Fault::check($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL), 'invalid_email');
        Fault::check(self::ready($this->db), 'schema_outdated', 409);
        if ($email === '') $this->db->query("DELETE FROM owner_alerts WHERE name='email'");
        else $this->db->query("INSERT INTO owner_alerts(name,value,created) VALUES('email',?,?) ON CONFLICT(name) DO UPDATE SET value=excluded.value,created=excluded.created", [$email, time()]);
        return ['alerts' => ['email' => $email]];
    }

    public function refused(array $app, string $code): void
    {
        try {
            if (!in_array($code, ['daily_limit', 'too_many'], true) || !$this->db->has('table', 'owner_alerts')) return;
            $to = $this->email();
            if ($to === '') return;
            $day = gmdate('Y-m-d');
            $count = (int)($this->db->one('SELECT count FROM usage_daily WHERE pid=? AND app=? AND day=? AND metric=?', [$app['pid'], $app['slug'], $day, 'refused.'.$code])['count'] ?? 0);
            if ($code === 'too_many' && $count < self::TOO_MANY) return;
            $claimed = $this->db->query('INSERT OR IGNORE INTO owner_alerts(name,value,created) VALUES(?,?,?)', ['sent:'.$app['pid'].'/'.$app['slug'].'/'.$day.'/'.$code, '1', time()])->rowCount();
            if ($claimed !== 1) return;
            $this->db->query("DELETE FROM owner_alerts WHERE name LIKE 'sent:%' AND created<?", [time() - 30 * 86400]);
            $transport = $this->transport($app['pid']);
            if ($transport === null) return;
            [$adapter, $from] = $transport;
            $project = $this->db->one('SELECT project,env,name FROM projects WHERE id=?', [$app['pid']]) ?? ['project' => '', 'env' => '', 'name' => ''];
            $name = ($app['name'] ?? '') !== '' ? $app['name'] : $app['slug'];
            $reset = gmdate('H:i', strtotime('tomorrow UTC') + 7200);
            $why = $code === 'daily_limit'
                ? 'reached its daily limit of '.number_format((int)$app['daily']).' requests. Most of its calls are refused (licenses, config and flags keep their own allowance)'
                : 'refused '.number_format($count).' requests today because too many came from one address or installation';
            $subject = 'Elmahdi Cloud: '.$name.' is refusing requests';
            $text = $project['name'].' ('.$project['project'].' / '.$project['env'].'): the app '.$name.' ('.$app['slug'].') '.$why.".\n\n"
                ."Daily counters reset at $reset Khartoum time (00:00 UTC). If this is normal use, raise the app's daily limit in the console, Apps.\n"
                .'You get this email at most once a day per app and reason. To stop it, clear the alert address in Settings.';
            $adapter->deliver($from, $to, $subject, $text, 'alert-'.substr(hash('sha256', $app['pid'].$app['slug'].$day.$code), 0, 32));
        } catch (\Throwable $e) {
            if (function_exists('log_message')) log_message('error', 'Owner alert not sent: {type}', ['type' => get_class($e)]);
        }
    }

    /** @return array{0:EmailAdapter,1:string}|null */
    private function transport(string $pid): ?array
    {
        if (self::$adapter !== null) return [self::$adapter, (string)self::$from];
        try {
            $params = (new Connectors($this->db, $this->secret))->read($pid, 'resend');
            if (filter_var($params['from'] ?? '', FILTER_VALIDATE_EMAIL)) return [new ResendAdapter($this->http ?? new ProviderHttp(), $params['secret']), $params['from']];
        } catch (\Throwable) {
        }
        if (!function_exists('config')) return null;
        $email = config('Email');
        return filter_var($email->fromEmail ?? '', FILTER_VALIDATE_EMAIL) && ($email->SMTPHost ?? '') !== '' ? [new SmtpAdapter($email), $email->fromEmail] : null;
    }
}
