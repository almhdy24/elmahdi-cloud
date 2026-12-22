<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Owner actions for the sync relay (console page Sync). Counts, sizes and truncated ids only: the relay holds no names and
 * cannot read any payload, and none is shown. See docs/SYNC_RELAY.md.
 *
 *  sync-stats          totals, usage, groups (truncated ids), settings and the three switches for one app
 *  sync-settings       retention days, quota per group, quota per app (version-checked, audited)
 *  sync-switches       sets sync_enabled, sync_relay_enabled, sync_min_protocol in the published config AND the draft in one step,
 *                      so the owner can stop sync at once without publishing unrelated draft edits (version-checked, audited)
 *  sync-group-delete   deletes one group's mailbox, devices and snapshots (owner password, version-checked, audited)
 *  sync-link           sets or clears the app's sync link: it joins the sync space of a host app of the same environment
 *                      (contract 8.0; owner password, version-checked, audited). No chains, no self link; refused while the app
 *                      has groups of its own; unlinking while its devices are active in the host's groups needs revoke_devices.
 *
 * A linked app's page shows the space of its host (groups, quotas, retention); its own switches, usage and keys stay its own.
 */
final class SyncAdmin
{
    public const ACTIONS = ['sync-stats', 'sync-settings', 'sync-switches', 'sync-group-delete', 'sync-link'];
    /** Remote Config keys read by the apps and enforced by the relay (contract 11). Missing = off. */
    public const SWITCHES = ['sync_enabled' => 'boolean', 'sync_relay_enabled' => 'boolean', 'sync_min_protocol' => 'number'];

    public function __construct(private Db $db, private array $project, private string $root, private Platform $platform) {}

    private function sync(): SyncDb
    {
        return SyncDb::open($this->root);
    }

    public function handle(string $action, array $in, string $published): array
    {
        $app = $this->platform->app($this->project['id'], Fault::slug($in['app'] ?? ''), false);
        return match ($action) {
            'sync-stats' => $this->stats($app, $published),
            'sync-settings' => $this->settings($app, $in),
            'sync-switches' => $this->switches($app, $in),
            'sync-group-delete' => $this->deleteGroup($app, $in),
            'sync-link' => $this->link($app, $in),
        };
    }

    /** The switches as the relay sees them for this app, plus the published and draft defaults. */
    public static function effective(string $pid, string $published, array $app): array
    {
        $values = (array)Flags::resolve($pid, $published, ['app' => $app['slug'], 'platform' => $app['platform']]);
        $min = $values['sync_min_protocol'] ?? 1;
        return [
            'sync_enabled' => ($values['sync_enabled'] ?? false) === true,
            'relay_enabled' => ($values['sync_relay_enabled'] ?? false) === true,
            // Missing = 1. Present but not a whole number = invalid, and the relay refuses every request (fail closed).
            'min_protocol' => is_int($min) || (is_float($min) && floor($min) === $min && abs($min) < 1e9) ? (int)$min : null,
        ];
    }

    private static function defaults(string $body): array
    {
        $out = [];
        foreach (json_decode($body, true) ?: [] as $flag) {
            if (isset(self::SWITCHES[$flag['key'] ?? ''])) $out[$flag['key']] = ['value' => $flag['default'] ?? null, 'rules' => count($flag['rules'] ?? [])];
        }
        return $out;
    }

    private function stats(array $app, string $published): array
    {
        $pid = $this->project['id'];
        $db = $this->sync();
        $own = $app['slug'];
        // Groups, totals and settings are the space's (the host's when linked); usage, keys and switches stay this app's.
        $slug = SyncRelay::spaceOf($db, $pid, $own);
        $groups = $db->rows('SELECT g.id,g.gid,g.created,g.last_ms,g.next_cursor,g.floor,g.used_bytes,
            (SELECT count(*) FROM sync_devices d WHERE d.grp=g.id AND d.revoked=0) active,
            (SELECT count(*) FROM sync_devices d WHERE d.grp=g.id AND d.revoked=1) revoked,
            (SELECT count(*) FROM sync_entries e WHERE e.grp=g.id) entries,
            (SELECT u.size FROM sync_snapshots s JOIN sync_uploads u ON u.id=s.upload WHERE s.grp=g.id) snapshot
            FROM sync_groups g WHERE g.pid=? AND g.app=? ORDER BY g.last_ms DESC,g.id DESC LIMIT 100', [$pid, $slug]);
        $t = $db->one('SELECT count(*) groups FROM sync_groups WHERE pid=? AND app=?', [$pid, $slug]);
        $d = $db->one('SELECT coalesce(sum(d.revoked=0),0) active,coalesce(sum(d.revoked=1),0) revoked FROM sync_devices d JOIN sync_groups g ON g.id=d.grp WHERE g.pid=? AND g.app=?', [$pid, $slug]);
        $usage = $db->rows('SELECT day,requests,errors,bytes_in,bytes_out FROM sync_usage WHERE pid=? AND app=? AND day>=? ORDER BY day DESC', [$pid, $own, gmdate('Y-m-d', time() - 13 * 86400)]);
        $sum = static fn(array $rows, string $k) => array_sum(array_map(static fn($r) => (int)$r[$k], $rows));
        $week = array_filter($usage, static fn($r) => $r['day'] >= gmdate('Y-m-d', time() - 6 * 86400));
        $today = array_values(array_filter($usage, static fn($r) => $r['day'] === gmdate('Y-m-d')))[0] ?? ['requests' => 0, 'errors' => 0, 'bytes_in' => 0, 'bytes_out' => 0];
        $draft = (string)($this->db->one('SELECT draft FROM projects WHERE id=?', [$pid])['draft'] ?? '[]');
        $keys = 0;
        foreach ($this->db->rows('SELECT k.scopes FROM keys k JOIN app_keys a ON a.kid=k.id WHERE k.pid=? AND a.app=? AND k.revoked IS NULL', [$pid, $own]) as $k) {
            if (in_array('sync.use', json_decode($k['scopes'], true) ?: [], true)) $keys++;
        }
        return [
            'scope' => ['app' => in_array('sync.use', $app['scopes'], true), 'keys' => $keys],
            'switches' => ['effective' => self::effective($pid, $published, $app), 'published' => (object)self::defaults($published), 'draft' => (object)self::defaults($draft)],
            'settings' => SyncRelay::settings($db, $pid, $slug),
            'ranges' => SyncRelay::SETTINGS,
            'totals' => ['groups' => (int)$t['groups'], 'devices' => (int)$d['active'], 'revoked' => (int)$d['revoked'], 'bytes' => SyncRelay::appBytes($db, $pid, $slug),
                'requests_today' => (int)$today['requests'], 'errors_today' => (int)$today['errors'],
                'requests_7d' => $sum($week, 'requests'), 'errors_7d' => $sum($week, 'errors'), 'bytes_in_7d' => $sum($week, 'bytes_in'), 'bytes_out_7d' => $sum($week, 'bytes_out')],
            'usage' => array_map(static fn($r) => ['day' => $r['day'], 'requests' => (int)$r['requests'], 'errors' => (int)$r['errors'], 'bytes_in' => (int)$r['bytes_in'], 'bytes_out' => (int)$r['bytes_out']], $usage),
            'groups' => array_map(static fn($g) => ['ref' => (int)$g['id'], 'id' => substr($g['gid'], 0, 8), 'devices' => (int)$g['active'], 'revoked' => (int)$g['revoked'],
                'bytes' => (int)$g['used_bytes'] + (int)$g['snapshot'], 'entries' => (int)$g['entries'], 'head' => (int)$g['next_cursor'] - 1, 'floor' => (int)$g['floor'],
                'snapshot' => $g['snapshot'] !== null, 'created' => intdiv((int)$g['created'], 1000), 'last' => intdiv((int)$g['last_ms'], 1000)], $groups),
            'last_purge' => ($p = $db->meta('last_purge_ms')) === null ? null : intdiv((int)$p, 1000),
            'link' => ['host' => $slug === $own ? null : $slug,
                'guests' => array_map(static fn($r) => $r['app'], $db->rows('SELECT app FROM sync_links WHERE pid=? AND host=? ORDER BY app', [$pid, $own])),
                'own_devices' => (int)$db->one('SELECT count(*) n FROM sync_devices d JOIN sync_groups g ON g.id=d.grp WHERE g.pid=? AND g.app=? AND d.origin=? AND d.revoked=0', [$pid, $slug, $own])['n']],
            'crypto' => Ed25519::backend(),
        ];
    }

    /** Version check, the change, version bump and audit row in one console transaction. */
    private function audited(array $in, string $action, callable $work): mixed
    {
        return $this->db->atomic(function () use ($in, $action, $work) {
            $row = $this->db->one('SELECT version FROM projects WHERE id=?', [$this->project['id']]);
            Fault::check($row && $row['version'] === ($in['version'] ?? null), 'stale', 409);
            $out = $work();
            $this->db->query('UPDATE projects SET version=version+1 WHERE id=?', [$this->project['id']]);
            $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)', [$this->project['id'], $action, time()]);
            return $out;
        });
    }

    private function settings(array $app, array $in): array
    {
        // A linked app has no settings of its own: retention and quotas are the host's.
        Fault::check(SyncRelay::spaceOf($this->sync(), $this->project['id'], $app['slug']) === $app['slug'], 'sync_linked', 409);
        $v = [];
        foreach (SyncRelay::SETTINGS as $k => [, $min, $max]) $v[$k] = Platform::number($in, $k, $min, $max);
        Fault::check($v['app_quota_mb'] >= $v['group_quota_mb'], 'invalid_sync_settings');
        $db = $this->sync();
        $this->audited($in, 'sync-settings', fn() => $db->query('INSERT INTO sync_settings(pid,app,retention_days,group_quota_mb,app_quota_mb,updated) VALUES(?,?,?,?,?,?)
            ON CONFLICT(pid,app) DO UPDATE SET retention_days=excluded.retention_days,group_quota_mb=excluded.group_quota_mb,app_quota_mb=excluded.app_quota_mb,updated=excluded.updated',
            [$this->project['id'], $app['slug'], $v['retention_days'], $v['group_quota_mb'], $v['app_quota_mb'], time()]));
        return ['settings' => SyncRelay::settings($db, $this->project['id'], $app['slug'])];
    }

    /** Sets the switch defaults in a config list, keeping any targeting rules. */
    private static function apply(string $body, array $values): string
    {
        $list = json_decode($body, true, 32) ?: [];
        foreach ($values as $key => $value) {
            $type = self::SWITCHES[$key];
            $found = false;
            foreach ($list as &$flag) {
                if (($flag['key'] ?? '') !== $key) continue;
                Fault::check(($flag['type'] ?? '') === $type, 'flag_type_conflict', 409);
                $flag['default'] = $value;
                $found = true;
            }
            unset($flag);
            if (!$found) $list[] = ['key' => $key, 'type' => $type, 'default' => $value, 'rules' => []];
        }
        return Flags::compile($list);
    }

    private function switches(array $app, array $in): array
    {
        $values = [];
        foreach (['sync_enabled', 'sync_relay_enabled'] as $k) {
            Fault::check(is_bool($in[$k] ?? null), 'invalid_input');
            $values[$k] = $in[$k];
        }
        $values['sync_min_protocol'] = Platform::number($in, 'sync_min_protocol', 1, 1000);
        $pid = $this->project['id'];
        $this->audited($in, 'sync-switches', function () use ($pid, $values) {
            $p = $this->db->one('SELECT revision,draft FROM projects WHERE id=?', [$pid]);
            $live = $this->db->one('SELECT body FROM releases WHERE pid=? AND revision=?', [$pid, $p['revision']])['body'] ?? '[]';
            $body = self::apply($live, $values);
            $reason = 'Sync switches: sync '.($values['sync_enabled'] ? 'on' : 'off').', relay '.($values['sync_relay_enabled'] ? 'on' : 'off').', minimum protocol '.$values['sync_min_protocol'];
            $this->db->query('INSERT INTO releases VALUES(?,?,?,?,?)', [$pid, $p['revision'] + 1, $body, $reason, time()]);
            $this->db->query('UPDATE projects SET revision=revision+1,draft=? WHERE id=?', [self::apply($p['draft'], $values), $pid]);
        });
        $published = $this->db->one('SELECT r.body FROM releases r JOIN projects p ON p.id=r.pid AND p.revision=r.revision WHERE p.id=?', [$pid])['body'] ?? '[]';
        return ['effective' => self::effective($pid, $published, $app)];
    }

    private function deleteGroup(array $app, array $in): array
    {
        $ref = $in['ref'] ?? null;
        Fault::check(is_int($ref) && $ref > 0, 'invalid_input');
        $db = $this->sync();
        $space = SyncRelay::spaceOf($db, $this->project['id'], $app['slug']);
        $this->audited($in, 'sync-group-delete', function () use ($db, $ref, $space) {
            Fault::check($db->one('SELECT 1 FROM sync_groups WHERE id=? AND pid=? AND app=?', [$ref, $this->project['id'], $space]), 'not_found', 404);
            SyncRelay::deleteGroup($db, $ref);
        });
        $db->shrink();
        return ['deleted' => true];
    }

    /**
     * Sync link (contract 8.0). `host` = slug of an app of this project and environment, or null to unlink. Linking makes this
     * app's devices join the host's groups; clients never choose it. Refused: self link, chains (the host is linked, or this app
     * is a host), an app that still has groups of its own (`sync_link_in_use`: they would become unreachable). Unlinking (or
     * moving) while this app's devices are active in the old host's groups needs `revoke_devices: true`, which unlinks
     * (tombstones) exactly those devices in the same step; otherwise `sync_link_in_use` with their count.
     */
    private function link(array $app, array $in): array
    {
        $pid = $this->project['id'];
        $slug = $app['slug'];
        $host = $in['host'] ?? null;
        Fault::check($host === null || is_string($host), 'invalid_input');
        if ($host !== null) {
            $host = Fault::slug($host);
            Fault::check($host !== $slug, 'invalid_sync_link');
            $this->platform->app($pid, $host, false);   // an app of this project and environment (unknown_app 404)
        }
        $revoke = ($in['revoke_devices'] ?? false) === true;
        $db = $this->sync();
        $revoked = $this->audited($in, 'sync-link', fn() => $db->atomic(function () use ($db, $pid, $slug, $host, $revoke) {
            $current = $db->one('SELECT host FROM sync_links WHERE pid=? AND app=?', [$pid, $slug])['host'] ?? null;
            if ($host !== null && $host !== $current) {
                Fault::check(!$db->one('SELECT 1 FROM sync_links WHERE pid=? AND app=?', [$pid, $host]), 'invalid_sync_link');
                Fault::check(!$db->one('SELECT 1 FROM sync_links WHERE pid=? AND host=?', [$pid, $slug]), 'invalid_sync_link');
                Fault::check(!$db->one('SELECT 1 FROM sync_groups WHERE pid=? AND app=?', [$pid, $slug]), 'sync_link_in_use', 409);
            }
            $gone = 0;
            if ($current !== null && $current !== $host) {
                $devices = $db->rows('SELECT d.grp,d.device FROM sync_devices d JOIN sync_groups g ON g.id=d.grp WHERE g.pid=? AND g.app=? AND d.origin=? AND d.revoked=0',
                    [$pid, $current, $slug]);
                if ($devices !== [] && !$revoke) throw new Fault('sync_link_in_use', 409, ['devices' => count($devices)]);
                foreach ($devices as $d) SyncRelay::tombstone($db, (int)$d['grp'], $d['device'], (int)floor(microtime(true) * 1000));
                $gone = count($devices);
            }
            if ($host === null) $db->query('DELETE FROM sync_links WHERE pid=? AND app=?', [$pid, $slug]);
            elseif ($host !== $current) $db->query('INSERT INTO sync_links(pid,app,host,created) VALUES(?,?,?,?) ON CONFLICT(pid,app) DO UPDATE SET host=excluded.host,created=excluded.created',
                [$pid, $slug, $host, time()]);
            return $gone;
        }));
        return ['link' => ['host' => $host], 'revoked' => $revoked];
    }
}
