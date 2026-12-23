<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Waraqatak sync relay, contract v1.0.0-rc.2 section 8 (docs/SYNC_RELAY.md, docs/SYNC_RELAY_NOTES.md).
 *
 * The gateway has already resolved the project and app, checked the public key and its `sync.use` scope, metered the
 * request and applied the app budget. This class then, in order: kill switches, JSON body, device signature (timestamp
 * window, key, signature, nonce replay), group membership, rate limits by device and group, and the route itself.
 *
 * It stores sealed envelopes as opaque bytes. It reads only their clear headers and checks author signatures; it never
 * decrypts. Every query is scoped to the group row found from (project, app, group id), so a device of one group can never
 * read or write another group, and groups of different spaces are separate even when their ids are equal.
 *
 * Sync space (contract 8.0): groups live in the space of the requesting app, which is the app itself or, when the owner has
 * linked it, its host app of the same environment. The gateway resolves it; clients never name it. Each device keeps the
 * app it came through (`origin`) and is refused through any other app, so its licence, key and metering stay its own app's.
 */
final class SyncRelay
{
    public const PROTOCOL = 1;
    public const SCHEMA = 1;
    public const PARTS = ['status','group-create','devices-add','devices-revoke','devices-list','hello','push','pull','ack','snapshot-put','snapshot-get','keys-put','keys-get','pair-post','pair-get'];
    /** Routes that need a licence confirmation younger than `licence_ms` (contract 8.2.1). Never unlink, status, key delivery. */
    public const FRESH = ['devices-list','push','pull','ack','snapshot-put','snapshot-get'];
    public const PLATFORMS = ['android','windows','ios','macos','linux'];
    /** Largest request body: 6 MiB of envelopes as base64url inside JSON is about 8.1 MiB. Only these routes get it. */
    public const BODY_LARGE = 9437184;
    public const BODY_PAIR = 16384;
    public const BODY_SMALL = 65536;
    public const DEFAULTS = [
        'max_devices' => 4, 'per_platform' => ['windows' => 1, 'android' => 3],
        'envelope_bytes' => 1048576, 'batches_per_push' => 50, 'push_bytes' => 6291456,
        'snapshot_bytes' => 67108864, 'snapshot_part_bytes' => 4194304, 'snapshot_parts' => 16,
        'pull_limit' => 200, 'pull_bytes' => 6291456,
        'pair_ttl_ms' => 300000, 'pair_box_bytes' => 8192, 'pair_slots' => 500, 'key_box_bytes' => 8192, 'revoke_batches' => 4,
        'licence_ms' => 86400000, 'snapshot_max_age_ms' => 86400000, 'upload_ttl_ms' => 3600000,
        'skew_ms' => 300000, 'nonce_ttl_ms' => 600000,
        'device_per_minute' => 600, 'group_per_minute' => 3000, 'creates_per_day' => 10, 'groups_per_app' => 500,
        'pair_per_minute' => 20, 'pair_get_per_minute' => 120, 'pair_client_per_minute' => 30,
    ];
    /** Owner settings (sync-settings) and their ranges. */
    public const SETTINGS = ['retention_days' => [30, 1, 365], 'group_quota_mb' => [256, 16, 1024], 'app_quota_mb' => [512, 16, 4096]];

    private array $limits;
    private array $settings;
    private int $bytesOut = 0;
    /** The sync space: the host app when this app is linked, else the app itself. */
    private string $space;

    /**
     * @param string $app the requesting app (route, key, licence, metering). `space` in $ctx is the resolved sync space and
     *        `host_flags` the host app's switches when linked (null otherwise).
     * @param array{root:string,flags:array{sync_enabled:bool,relay_enabled:bool,min_protocol:?int},licence:\Closure,installation:string,ip:string,
     *              space?:string,host_flags?:?array,once?:?\Closure,limits?:array,now?:?\Closure} $ctx
     */
    public function __construct(private SyncDb $db, private string $pid, private string $app, private array $ctx)
    {
        $this->limits = ($ctx['limits'] ?? []) + self::DEFAULTS;
        $this->space = $ctx['space'] ?? $app;
        $this->settings = self::settings($db, $pid, $this->space);
    }

    /** The space of an app: its host when linked (contract 8.0). */
    public static function spaceOf(SyncDb $db, string $pid, string $app): string
    {
        return (string)($db->one('SELECT host FROM sync_links WHERE pid=? AND app=?', [$pid, $app])['host'] ?? $app);
    }

    public static function bodyLimit(string $part): int
    {
        return match ($part) { 'push', 'snapshot-put' => self::BODY_LARGE, 'pair-post' => self::BODY_PAIR, default => self::BODY_SMALL };
    }

    public static function settings(SyncDb $db, string $pid, string $app): array
    {
        $row = $db->one('SELECT retention_days,group_quota_mb,app_quota_mb FROM sync_settings WHERE pid=? AND app=?', [$pid, $app]);
        $out = [];
        foreach (self::SETTINGS as $k => [$default]) $out[$k] = (int)($row[$k] ?? $default);
        return $out;
    }

    public function bytesOut(): int
    {
        return $this->bytesOut;
    }

    private function now(): int
    {
        return isset($this->ctx['now']) ? ($this->ctx['now'])() : (int)floor(microtime(true) * 1000);
    }

    // ----- entry ----------------------------------------------------------------------------------------------------

    /** @param array<string,string> $headers lower-case names */
    public function handle(string $part, string $path, array $headers, string $body): array
    {
        Fault::check(in_array($part, self::PARTS, true), 'not_found', 404);
        if ($part !== 'status') $this->killSwitches();
        Fault::check(strlen($body) <= self::bodyLimit($part), 'too_large', 413);
        $in = json_decode($body, true, 8);
        Fault::check(is_array($in) && str_starts_with(ltrim($body), '{'), 'invalid_json', 400);
        // The gateway's meter (ctx 'meter', A2) runs only now: unsigned pairing on its own small counter, everything else
        // after the device signature was accepted, so junk requests never use an app's allowance.
        $meter = $this->ctx['meter'] ?? null;
        if ($part === 'pair-post' || $part === 'pair-get') {
            if ($meter) $meter(false);
            return $part === 'pair-post' ? $this->pairPost($in) : $this->pairGet($in);
        }
        [$group, $device, $actor] = $this->authenticate($part, $path, $headers, $body, $in);
        if ($meter) $meter(true);
        if (in_array($part, self::FRESH, true)) {
            // Licence freshness (contract 8.2.1): the client says hello (which re-checks the licence) and retries once.
            Fault::check($this->now() - (int)$actor['licence_ms'] < $this->limits['licence_ms'], 'hello_required', 428);
        }
        return match ($part) {
            'status' => $this->status(),
            'group-create' => $this->createGroup($group, $device, $in),
            'devices-add' => $this->addDevice($group, $actor, $in),
            'devices-revoke' => $this->revokeDevice($group, $actor, $in),
            'keys-put' => $this->keysPut($group, $actor, $in),
            'keys-get' => $this->keysGet($group, $actor),
            'devices-list' => $this->listDevices($group),
            'hello' => $this->hello($group, $headers, $in),
            'push' => $this->pushOnce($group, $device, $body, $in),
            'pull' => $this->pull($group, $in),
            'ack' => $this->ack($group, $actor, $in),
            'snapshot-put' => $this->putSnapshot($group, $actor, $in),
            'snapshot-get' => $this->getSnapshot($group, $in),
        };
    }

    /** The app's own switches combined with the host's (contract 8.0): either one can stop a device. */
    private function switches(): array
    {
        $own = $this->ctx['flags'];
        $host = $this->ctx['host_flags'] ?? null;
        if ($host === null) return $own;
        $min = [$own['min_protocol'], $host['min_protocol']];
        return ['sync_enabled' => $own['sync_enabled'] === true && $host['sync_enabled'] === true,
            'relay_enabled' => $own['relay_enabled'] === true && $host['relay_enabled'] === true,
            'min_protocol' => in_array(null, $min, true) ? null : max($min)];
    }

    private function flags(): array
    {
        $f = $this->switches();
        return ['min_protocol' => $f['min_protocol'] ?? 0, 'relay_enabled' => $f['relay_enabled'] === true, 'sync_enabled' => $f['sync_enabled'] === true];
    }

    /** Missing flag = off (contract 11). A sync_min_protocol this relay cannot serve stops every request. */
    private function killSwitches(): void
    {
        $f = $this->switches();
        if ($f['sync_enabled'] !== true) throw new Fault('sync_disabled', 503, ['retry_after' => 3600]);
        if ($f['relay_enabled'] !== true) throw new Fault('relay_disabled', 503, ['retry_after' => 3600]);
        Fault::check(is_int($f['min_protocol']) && $f['min_protocol'] >= 1 && $f['min_protocol'] <= self::PROTOCOL, 'protocol_mismatch', 422);
    }

    private function limit(string $bucket, string $key, int $max): void
    {
        try {
            Budget::check($this->ctx['root'], 'sync-'.$bucket, $this->pid.'/'.$this->space.'/'.$key, $max);
        } catch (Fault $e) {
            if ($e->getCode() === 429) throw new Fault('rate_limited', 429, $e->details);
            throw $e;
        }
    }

    // ----- device signature (contract 8.2) --------------------------------------------------------------------------

    /** @return array{0:array,1:string,2:?array} group row (or the requested id for group/create), device id, device row */
    private function authenticate(string $part, string $path, array $h, string $body, array $in): array
    {
        $gid = $h['x-sync-group'] ?? '';
        $device = $h['x-sync-device'] ?? '';
        $ts = $h['x-sync-timestamp'] ?? '';
        $nonce = $h['x-sync-nonce'] ?? '';
        $signature = SyncEnvelope::unb64u($h['x-sync-signature'] ?? '', 64);
        Fault::check(SyncEnvelope::isId($gid) && SyncEnvelope::isId($device) && preg_match('/^[0-9]{1,16}$/D', $ts) === 1
            && SyncEnvelope::unb64u($nonce, 16) !== null && $signature !== null, 'bad_signature', 401);
        $now = $this->now();
        Fault::check(abs((int)$ts - $now) <= $this->limits['skew_ms'], 'clock_skew', 401);
        $group = $this->db->one('SELECT * FROM sync_groups WHERE pid=? AND app=? AND gid=?', [$this->pid, $this->space, $gid]);
        $row = null;
        if ($part === 'group-create') {
            // Signed by the founder with the key in the body (contract 8.3); the header must name the device of that key.
            $key = SyncEnvelope::unb64u($in['sign_pub'] ?? null, 32);
            Fault::check($key !== null, 'bad_signature', 401);
            Fault::check(SyncEnvelope::deviceId($key) === $device, 'bad_signature', 401);
        } else {
            // Unknown group and unknown device give the same answer, so nothing is learnt about which groups exist.
            $row = $group ? $this->db->one('SELECT * FROM sync_devices WHERE grp=? AND device=?', [$group['id'], $device]) : null;
            // A device answers only through its own app: same answer as unknown, so nothing is learnt across apps.
            Fault::check($row !== null && ($row['origin'] === null || $row['origin'] === $this->app), 'unknown_device', 403);
            $key = $row['sign_pub'];
        }
        $text = "WQS1-REQ\nPOST\n".$path."\n".$gid."\n".$device."\n".$ts."\n".$nonce."\n".hash('sha256', $body);
        Fault::check(Ed25519::verify($signature, $text, $key), 'bad_signature', 401);
        // Replay: a (device, nonce) is accepted once within the window. The primary key makes the claim atomic.
        $claimed = $this->db->query('INSERT OR IGNORE INTO sync_nonces(scope,device,nonce,at) VALUES(?,?,?,?)', [$this->pid.'/'.$this->app, $device, $nonce, $now])->rowCount();
        Fault::check($claimed === 1, 'replayed_request', 401);
        if ($row !== null) {
            Fault::check((int)$row['revoked'] === 0, 'device_revoked', 403);
            $this->limit('device', $gid.'/'.$device, $this->limits['device_per_minute']);
            $this->limit('group', $gid, $this->limits['group_per_minute']);
            // An added device is bound to the app of its first signed request (only it holds its key).
            $this->db->query('UPDATE sync_devices SET last_seen_ms=?,origin=coalesce(origin,?) WHERE grp=? AND device=?', [$now, $this->app, $group['id'], $device]);
            $row['origin'] ??= $this->app;
            return [$group, $device, $row];
        }
        $this->limit('device', $gid.'/'.$device, $this->limits['device_per_minute']);
        return [$group ?: ['gid' => $gid], $device, null];
    }

    private function requireAdmin(?array $actor): void
    {
        Fault::check($actor !== null && (int)$actor['admin'] === 1, 'not_admin', 403);
    }

    /** Licence of the caller's installation in the requesting app (contract 11); on success the given devices are stamped. */
    private function licence(?int $group = null, array $devices = []): void
    {
        Fault::check(($this->ctx['licence'])() === true, 'licence_required', 402);
        foreach ($devices as $d) $this->db->query('UPDATE sync_devices SET licence_ms=? WHERE grp=? AND device=?', [$this->now(), $group, $d]);
    }

    private function platform(mixed $v): string
    {
        Fault::check(is_string($v) && in_array($v, self::PLATFORMS, true), 'invalid_input');
        return $v;
    }

    // ----- routes ---------------------------------------------------------------------------------------------------

    private function publicLimits(): array
    {
        $l = $this->limits;
        return ['max_devices' => $l['max_devices'], 'per_platform' => (object)$l['per_platform'], 'envelope_bytes' => $l['envelope_bytes'],
            'batches_per_push' => $l['batches_per_push'], 'push_bytes' => $l['push_bytes'], 'group_bytes' => $this->settings['group_quota_mb'] * 1048576,
            'snapshot_bytes' => $l['snapshot_bytes'], 'snapshot_part_bytes' => $l['snapshot_part_bytes'], 'pull_limit' => $l['pull_limit'],
            'retention_days' => $this->settings['retention_days'], 'pair_ttl_ms' => $l['pair_ttl_ms'], 'pair_box_bytes' => $l['pair_box_bytes'],
            'snapshot_parts' => $l['snapshot_parts'], 'licence_ms' => $l['licence_ms'], 'pull_bytes' => $l['pull_bytes'],
            'body_bytes' => self::BODY_LARGE, 'device_per_minute' => $l['device_per_minute'], 'group_per_minute' => $l['group_per_minute']];
    }

    private function status(): array
    {
        return ['server_time_ms' => $this->now(), 'flags' => $this->flags(), 'limits' => $this->publicLimits()];
    }

    private function createGroup(array $group, string $device, array $in): array
    {
        Fault::check(SyncEnvelope::isId($in['group'] ?? null), 'invalid_group');
        Fault::check($in['group'] === $group['gid'], 'group_mismatch');
        $platform = $this->platform($in['platform'] ?? null);
        $key = SyncEnvelope::unb64u($in['sign_pub'], 32);
        $this->licence();
        Fault::check(!isset($group['id']), 'group_exists', 409);
        // At most a few new groups per installation and day (contract 8.5). The key is stored only as an HMAC.
        $client = $this->ctx['installation'] !== '' ? hash_hmac('sha256', 'sync-create/'.$this->ctx['installation'], $this->ctx['secret'] ?? '') : 'ip/'.$this->ctx['ip'];
        $bucket = hash('sha256', $this->pid.'/'.$this->space.'/'.$client);
        $now = $this->now();
        return $this->db->atomic(function () use ($group, $device, $platform, $key, $bucket, $now) {
            $day = gmdate('Y-m-d', intdiv($now, 1000));
            $n = (int)($this->db->one('SELECT n FROM sync_counters WHERE bucket=? AND day=?', [$bucket, $day])['n'] ?? 0);
            if ($n >= $this->limits['creates_per_day']) throw new Fault('rate_limited', 429, ['retry_after' => 86400 - intdiv($now, 1000) % 86400]);
            Fault::check(!$this->db->one('SELECT 1 FROM sync_groups WHERE pid=? AND app=? AND gid=?', [$this->pid, $this->space, $group['gid']]), 'group_exists', 409);
            $count = (int)$this->db->one('SELECT count(*) n FROM sync_groups WHERE pid=? AND app=?', [$this->pid, $this->space])['n'];
            Fault::check($count < $this->limits['groups_per_app'], 'group_quota', 409);
            $this->db->query('INSERT INTO sync_counters(bucket,day,n) VALUES(?,?,1) ON CONFLICT(bucket,day) DO UPDATE SET n=n+1', [$bucket, $day]);
            $this->db->query('INSERT INTO sync_groups(pid,app,gid,created,last_ms) VALUES(?,?,?,?,?)', [$this->pid, $this->space, $group['gid'], $now, $now]);
            $id = (int)$this->db->one('SELECT id FROM sync_groups WHERE pid=? AND app=? AND gid=?', [$this->pid, $this->space, $group['gid']])['id'];
            // The licence was confirmed above, so the founder starts with a fresh stamp (contract 8.2.1).
            $this->db->query('INSERT INTO sync_devices(grp,device,sign_pub,platform,admin,created,last_seen_ms,origin,licence_ms) VALUES(?,?,?,?,1,?,?,?,?)',
                [$id, $device, new SyncBlob($key), $platform, $now, $now, $this->app, $now]);
            return [];
        });
    }

    private function addDevice(array $group, array $actor, array $in): array
    {
        $this->requireAdmin($actor);
        $key = SyncEnvelope::unb64u($in['sign_pub'] ?? null, 32);
        Fault::check($key !== null, 'invalid_input');
        $platform = $this->platform($in['platform'] ?? null);
        $admin = $in['admin'] ?? false;
        Fault::check(is_bool($admin), 'invalid_input');
        $this->licence((int)$group['id'], [$actor['device']]);
        $id = SyncEnvelope::deviceId($key);
        return $this->db->atomic(function () use ($group, $id, $key, $platform, $admin) {
            $existing = $this->db->one('SELECT revoked FROM sync_devices WHERE grp=? AND device=?', [$group['id'], $id]);
            if ($existing && (int)$existing['revoked'] === 0) return [];   // already admitted: a no-op (contract 14)
            Fault::check(!$existing, 'device_revoked', 409);
            $active = $this->db->rows('SELECT platform FROM sync_devices WHERE grp=? AND revoked=0', [$group['id']]);
            $same = count(array_filter($active, static fn($d) => $d['platform'] === $platform));
            $cap = $this->limits['per_platform'][$platform] ?? $this->limits['max_devices'];
            Fault::check(count($active) < $this->limits['max_devices'] && $same < $cap, 'device_cap', 409);
            $now = $this->now();
            // Stamped with the admin's confirmation so it can sync at once; its own hello re-confirms in its own app. Its origin app
            // is bound at its first signed request.
            $this->db->query('INSERT INTO sync_devices(grp,device,sign_pub,platform,admin,created,licence_ms) VALUES(?,?,?,?,?,?,?)',
                [$group['id'], $id, new SyncBlob($key), $platform, (int)$admin, $now, $now]);
            return [];
        });
    }

    /**
     * Unlink (contract 6.7, 8.4): the device loses every right at once. Only a tombstone stays (id, public key, revoked flag), so the
     * device is answered `device_revoked` and its envelopes keep being refused. Its unfinished snapshot uploads and any snapshot it
     * authored are deleted (a snapshot by a revoked author is never handed out anyway).
     */
    private function revokeDevice(array $group, array $actor, array $in): array
    {
        $target = $in['device'] ?? null;
        Fault::check(SyncEnvelope::isId($target), 'invalid_input');
        Fault::check((int)$actor['admin'] === 1 || $target === $actor['device'], 'not_admin', 403);
        // An admin unlinking another device may attach the batches carrying the new-key wraps (contract 6.7). They are stored
        // after the revocation and never need a fresh licence confirmation, so key rotation is always delivered.
        $batches = $in['batches'] ?? [];
        Fault::check(is_array($batches) && array_is_list($batches), 'invalid_input');
        Fault::check($batches === [] || ((int)$actor['admin'] === 1 && $target !== $actor['device']), 'not_admin', 403);
        Fault::check(count($batches) <= $this->limits['revoke_batches'], 'too_large', 413);
        $this->db->atomic(function () use ($group, $target) {
            Fault::check($this->db->one('SELECT 1 FROM sync_devices WHERE grp=? AND device=?', [$group['id'], $target]), 'unknown_device', 404);
            self::tombstone($this->db, (int)$group['id'], $target, $this->now());
        });
        return $batches === [] ? [] : $this->push($group, ['batches' => $batches]);
    }

    /** Unlink: only (id, key, revoked) stays; ack, last seen, key slot, unfinished uploads and a snapshot it authored go. */
    public static function tombstone(SyncDb $db, int $group, string $device, int $now): void
    {
        $db->query('UPDATE sync_devices SET revoked=1,revoked_at=coalesce(revoked_at,?),ack_cursor=0,last_seen_ms=0 WHERE grp=? AND device=?', [$now, $group, $device]);
        $live = $db->one('SELECT s.upload FROM sync_snapshots s JOIN sync_uploads u ON u.id=s.upload WHERE s.grp=? AND u.device=?', [$group, $device]);
        if ($live) $db->query('DELETE FROM sync_snapshots WHERE grp=?', [$group]);
        foreach ($db->rows('SELECT id FROM sync_uploads WHERE grp=? AND device=?', [$group, $device]) as $u) self::dropUpload($db, (int)$u['id']);
        $db->query('DELETE FROM sync_keys WHERE grp=? AND device=?', [$group, $device]);
    }

    /** Key delivery (contract 6.7.1): an admin leaves an opaque sealed box for an active device of the group. */
    private function keysPut(array $group, array $actor, array $in): array
    {
        $this->requireAdmin($actor);
        $target = $in['device'] ?? null;
        $box = SyncEnvelope::unb64u($in['box'] ?? null);
        Fault::check(SyncEnvelope::isId($target) && $box !== null && $box !== '', 'invalid_input');
        Fault::check(strlen($box) <= $this->limits['key_box_bytes'], 'too_large', 413);
        $this->db->atomic(function () use ($group, $target, $box) {
            Fault::check($this->db->one('SELECT 1 FROM sync_devices WHERE grp=? AND device=? AND revoked=0', [$group['id'], $target]), 'unknown_device', 404);
            $this->db->query('INSERT INTO sync_keys(grp,device,box,at) VALUES(?,?,?,?) ON CONFLICT(grp,device) DO UPDATE SET box=excluded.box,at=excluded.at',
                [$group['id'], $target, new SyncBlob($box), $this->now()]);
        });
        return [];
    }

    /** The caller's own key delivery, or null. Never another device's. */
    private function keysGet(array $group, array $actor): array
    {
        $row = $this->db->one('SELECT box FROM sync_keys WHERE grp=? AND device=?', [$group['id'], $actor['device']]);
        if ($row) $this->bytesOut += strlen((string)$row['box']);
        return ['box' => $row ? SyncEnvelope::b64u((string)$row['box']) : null];
    }

    private function listDevices(array $group): array
    {
        $rows = $this->db->rows('SELECT device,platform,admin,revoked,last_seen_ms FROM sync_devices WHERE grp=? ORDER BY created,device', [$group['id']]);
        return ['devices' => array_map(static fn($d) => ['id' => $d['device'], 'platform' => $d['platform'], 'admin' => (int)$d['admin'] === 1,
            'revoked' => (int)$d['revoked'] === 1, 'last_seen_ms' => (int)$d['last_seen_ms']], $rows)];
    }

    private function vector(int $group): object
    {
        $v = [];
        foreach ($this->db->rows('SELECT replica,max(seq) s FROM sync_entries WHERE grp=? GROUP BY replica ORDER BY replica', [$group]) as $r) $v[$r['replica']] = (int)$r['s'];
        return (object)$v;
    }

    private function hello(array $group, array $headers, array $in): array
    {
        foreach (['protocol', 'min_protocol', 'schema', 'time_ms'] as $k) Fault::check(is_int($in[$k] ?? null), 'invalid_input');
        Fault::check(($in['group'] ?? null) === $group['gid'], 'group_mismatch');
        Fault::check($in['schema'] === self::SCHEMA, 'schema_mismatch');
        $min = $this->ctx['flags']['min_protocol'];
        Fault::check($in['min_protocol'] <= self::PROTOCOL && $in['protocol'] >= self::PROTOCOL && $in['protocol'] >= $min, 'protocol_mismatch');
        // Every session starts with hello: the licence is checked in this device's own app and stamped (contract 8.2.1).
        $this->licence((int)$group['id'], [$headers['x-sync-device']]);
        $now = $this->now();
        return ['hello' => ['flags' => $this->flags(), 'group' => $group['gid'], 'min_protocol' => self::PROTOCOL, 'peer_id' => 'relay',
            'protocol' => self::PROTOCOL, 'schema' => self::SCHEMA, 'time_ms' => $now, 'vector' => $this->vector((int)$group['id'])], 'server_time_ms' => $now,
            'snapshot_wanted' => $this->snapshotWanted($group)];
    }

    /** No usable snapshot for a lagging device: none, author unlinked, below the floor, or older than a day (contract 8.4). */
    private function snapshotWanted(array $group): bool
    {
        $s = $this->db->one('SELECT u.cursor,u.done_ms,d.revoked FROM sync_snapshots s JOIN sync_uploads u ON u.id=s.upload
            LEFT JOIN sync_devices d ON d.grp=s.grp AND d.device=u.device WHERE s.grp=?', [$group['id']]);
        $floor = (int)$this->db->one('SELECT floor FROM sync_groups WHERE id=?', [$group['id']])['floor'];
        return !$s || (int)($s['revoked'] ?? 1) === 1 || (int)$s['cursor'] < $floor || $this->now() - (int)$s['done_ms'] > $this->limits['snapshot_max_age_ms'];
    }

    private function pushOnce(array $group, string $device, string $body, array $in): array
    {
        $work = fn() => $this->push($group, $in);
        // Pushes are idempotent by (replica, seq) anyway; a retried request with the same Idempotency-Key gets the stored answer.
        if (isset($this->ctx['once'])) return ($this->ctx['once'])('sync-'.$group['gid'].'-'.$device, ['body_sha256' => hash('sha256', $body)], $work);
        return $work();
    }

    private function push(array $group, array $in): array
    {
        $list = $in['batches'] ?? null;
        Fault::check(is_array($list) && array_is_list($list), 'invalid_input');
        Fault::check(count($list) <= $this->limits['batches_per_push'], 'too_large', 413);
        $raw = [];
        $total = 0;
        foreach ($list as $item) {
            $bytes = SyncEnvelope::unb64u($item);
            $raw[] = $bytes;
            $total += $bytes === null ? 0 : strlen($bytes);
        }
        Fault::check($total <= $this->limits['push_bytes'], 'too_large', 413);
        unset($list, $in);
        // Stateless checks and signatures first, outside the write transaction.
        $checked = [];
        $keys = [];
        foreach ($this->db->rows('SELECT device,sign_pub,revoked FROM sync_devices WHERE grp=?', [$group['id']]) as $d) $keys[$d['device']] = $d;
        foreach ($raw as $i => $bytes) {
            $code = null;
            $env = null;
            if ($bytes === null) $code = 'bad_envelope';
            elseif (strlen($bytes) > $this->limits['envelope_bytes']) $code = 'too_large';
            else {
                try { $env = SyncEnvelope::parseBytes($bytes); } catch (Fault) { $code = 'bad_envelope'; }
            }
            if ($code === null && ($env['type'] !== 'b' || $env['group'] !== $group['gid'])) $code = 'group_mismatch';
            elseif ($code === null && !isset($keys[$env['device']])) $code = 'unknown_device';
            elseif ($code === null && (int)$keys[$env['device']]['revoked'] === 1) $code = 'device_revoked';
            elseif ($code === null && !SyncEnvelope::verify($env, $keys[$env['device']]['sign_pub'])) $code = 'bad_signature';
            $checked[$i] = $code ?? $env;
        }
        $result = $this->db->atomic(function () use ($group, $raw, $checked) {
            $accepted = 0;
            $duplicates = 0;
            $rejected = [];
            $g = $this->db->one('SELECT next_cursor,used_bytes FROM sync_groups WHERE id=?', [$group['id']]);
            $next = (int)$g['next_cursor'];
            $used = (int)$g['used_bytes'];
            $appUsed = self::appBytes($this->db, $this->pid, $this->space);
            $groupQuota = $this->settings['group_quota_mb'] * 1048576;
            $appQuota = $this->settings['app_quota_mb'] * 1048576;
            $now = $this->now();
            foreach ($checked as $i => $env) {
                if (is_string($env)) { $rejected[] = $env; continue; }
                // A device revoked while this push was being verified is refused too.
                $author = $this->db->one('SELECT revoked FROM sync_devices WHERE grp=? AND device=?', [$group['id'], $env['device']]);
                if (!$author || (int)$author['revoked'] === 1) { $rejected[] = $author ? 'device_revoked' : 'unknown_device'; continue; }
                $prior = $this->db->one('SELECT hash FROM sync_entries WHERE grp=? AND replica=? AND seq=?', [$group['id'], $env['replica'], $env['seq']]);
                if ($prior) {
                    if (hash_equals($prior['hash'], $env['hash'])) $duplicates++;
                    else {
                        $rejected[] = 'equivocation';
                        // Security event: truncated ids only, never bytes or keys.
                        if (function_exists('log_message')) log_message('warning', 'sync equivocation group {g} replica {r}', ['g' => substr($group['gid'], 0, 8), 'r' => substr($env['replica'], 0, 8)]);
                    }
                    continue;
                }
                $size = strlen($raw[$i]);
                if ($used + $size > $groupQuota || $appUsed + $size > $appQuota) { $rejected[] = 'group_quota'; continue; }
                $this->db->query('INSERT INTO sync_entries(grp,cursor,replica,seq,device,hash,size,at,body) VALUES(?,?,?,?,?,?,?,?,?)',
                    [$group['id'], $next, $env['replica'], $env['seq'], $env['device'], $env['hash'], $size, $now, new SyncBlob($raw[$i])]);
                $next++;
                $used += $size;
                $appUsed += $size;
                $accepted++;
            }
            $this->db->query('UPDATE sync_groups SET next_cursor=?,used_bytes=?,last_ms=? WHERE id=?', [$next, $used, $now, $group['id']]);
            return ['accepted' => $accepted, 'duplicates' => $duplicates, 'rejected' => $rejected];
        });
        return $result;
    }

    private function pull(array $group, array $in): array
    {
        $limit = $in['limit'] ?? 100;
        Fault::check(is_int($limit), 'invalid_input');
        $limit = max(1, min($this->limits['pull_limit'], $limit));
        $g = $this->db->one('SELECT next_cursor,floor FROM sync_groups WHERE id=?', [$group['id']]);
        if (array_key_exists('have', $in) && $in['have'] !== null) {
            $have = $in['have'];
            Fault::check(is_array($have) && count($have) <= 1000, 'invalid_cursor');
            foreach ($have as $r => $s) Fault::check(SyncEnvelope::isId((string)$r) && is_int($s) && $s >= 0, 'invalid_cursor');
            // Every replica the relay holds, entries above what the caller has, ordered by (replica, seq).
            $out = [];
            foreach ($this->db->rows('SELECT DISTINCT replica FROM sync_entries WHERE grp=? ORDER BY replica', [$group['id']]) as $r) {
                $rows = $this->db->rows('SELECT cursor,size FROM sync_entries WHERE grp=? AND replica=? AND seq>? ORDER BY seq LIMIT ?',
                    [$group['id'], $r['replica'], (int)($have[$r['replica']] ?? 0), $limit + 1]);
                foreach ($rows as $row) $out[] = $row;
                if (count($out) > $limit) break;
            }
            [$batches, $taken] = $this->page($group, array_slice($out, 0, $limit));
            $more = count($out) > $taken;
            return ['batches' => $batches, 'next_cursor' => $more ? null : (int)$g['next_cursor'] - 1, 'more' => $more];
        }
        $cursor = $in['cursor'] ?? 0;
        Fault::check(is_int($cursor) && $cursor >= 0, 'invalid_cursor');
        Fault::check($cursor >= (int)$g['floor'], 'cursor_expired', 410);
        $out = $this->db->rows('SELECT cursor,size FROM sync_entries WHERE grp=? AND cursor>? ORDER BY cursor LIMIT ?', [$group['id'], $cursor, $limit + 1]);
        [$batches, $taken, $last] = $this->page($group, array_slice($out, 0, $limit));
        return ['batches' => $batches, 'next_cursor' => $taken === 0 ? $cursor : $last, 'more' => count($out) > $taken];
    }

    /** Envelopes for a page, stopping early at the byte budget so a response stays well inside PHP's memory limit. */
    private function page(array $group, array $rows): array
    {
        $batches = [];
        $bytes = 0;
        $last = 0;
        foreach ($rows as $r) {
            if ($batches && $bytes + (int)$r['size'] > $this->limits['pull_bytes']) break;
            $body = $this->db->one('SELECT body FROM sync_entries WHERE grp=? AND cursor=?', [$group['id'], $r['cursor']]);
            if (!$body) break;   // removed by the retention purge in the meantime
            $batches[] = SyncEnvelope::b64u($body['body']);
            $bytes += (int)$r['size'];
            $last = (int)$r['cursor'];
        }
        $this->bytesOut += $bytes;
        return [$batches, count($batches), $last];
    }

    private function ack(array $group, array $actor, array $in): array
    {
        $cursor = $in['cursor'] ?? null;
        Fault::check(is_int($cursor) && $cursor >= 0, 'invalid_cursor');
        $this->db->query('UPDATE sync_devices SET ack_cursor=? WHERE grp=? AND device=? AND ack_cursor<? AND ?<(SELECT next_cursor FROM sync_groups WHERE id=?)',
            [$cursor, $group['id'], $actor['device'], $cursor, $cursor, $group['id']]);
        return [];
    }

    // ----- snapshots ------------------------------------------------------------------------------------------------

    public static function appBytes(SyncDb $db, string $pid, string $app): int
    {
        $log = (int)$db->one('SELECT coalesce(sum(used_bytes),0) n FROM sync_groups WHERE pid=? AND app=?', [$pid, $app])['n'];
        $snap = (int)$db->one('SELECT coalesce(sum(u.size),0) n FROM sync_uploads u JOIN sync_groups g ON g.id=u.grp WHERE g.pid=? AND g.app=?', [$pid, $app])['n'];
        return $log + $snap;
    }

    public static function dropUpload(Db $db, int $upload): void
    {
        $db->query('DELETE FROM sync_parts WHERE upload=?', [$upload]);
        $db->query('DELETE FROM sync_uploads WHERE id=?', [$upload]);
    }

    /**
     * One part: {snapshot, cursor} (the v1 package: the whole sealed snapshot). Several parts (contract 8.5):
     * {snapshot, cursor, part 0..parts-1, parts 2..16, sha256 of the whole}; each part at most 4 MiB. The snapshot is verified
     * (type s, this group, authored and signed by the caller) only when complete, then kept if its cursor is the newest.
     */
    private function putSnapshot(array $group, array $actor, array $in): array
    {
        $cursor = $in['cursor'] ?? null;
        $bytes = SyncEnvelope::unb64u($in['snapshot'] ?? null);
        Fault::check($bytes !== null, 'bad_envelope');
        Fault::check(is_int($cursor), 'invalid_cursor');
        $multi = array_key_exists('part', $in) || array_key_exists('parts', $in) || array_key_exists('sha256', $in);
        $part = 0;
        $parts = 1;
        $sha = hash('sha256', $bytes);
        if ($multi) {
            $part = $in['part'] ?? null;
            $parts = $in['parts'] ?? null;
            Fault::check(is_int($parts) && $parts >= 1 && $parts <= $this->limits['snapshot_parts'] && is_int($part) && $part >= 0 && $part < $parts
                && is_string($in['sha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $in['sha256']) === 1, 'invalid_input');
            Fault::check(strlen($bytes) <= $this->limits['snapshot_part_bytes'], 'too_large', 413);
            $sha = $in['sha256'];
        }
        Fault::check(strlen($bytes) <= $this->limits['snapshot_bytes'], 'too_large', 413);
        $appQuota = $this->settings['app_quota_mb'] * 1048576;
        $device = $actor['device'];
        $now = $this->now();
        // Stage the part. A new upload by the same device replaces its unfinished one.
        $upload = $this->db->atomic(function () use ($group, $device, $sha, $cursor, $parts, $part, $bytes, $appQuota, $now) {
            $u = $this->db->one('SELECT * FROM sync_uploads WHERE grp=? AND device=? AND done=0', [$group['id'], $device]);
            if ($u && !($u['sha256'] === $sha && (int)$u['cursor'] === $cursor && (int)$u['parts'] === $parts)) {
                self::dropUpload($this->db, (int)$u['id']);
                $u = null;
            }
            $old = $u ? strlen((string)($this->db->one('SELECT body FROM sync_parts WHERE upload=? AND idx=?', [$u['id'], $part])['body'] ?? '')) : 0;
            Fault::check(self::appBytes($this->db, $this->pid, $this->space) - $old + strlen($bytes) <= $appQuota, 'group_quota', 409);
            if (!$u) {
                $this->db->query('INSERT INTO sync_uploads(grp,device,sha256,cursor,parts,size,started) VALUES(?,?,?,?,?,0,?)', [$group['id'], $device, $sha, $cursor, $parts, $now]);
                $u = $this->db->one('SELECT * FROM sync_uploads WHERE grp=? AND device=? AND done=0', [$group['id'], $device]);
            }
            $this->db->query('INSERT INTO sync_parts(upload,idx,body) VALUES(?,?,?) ON CONFLICT(upload,idx) DO UPDATE SET body=excluded.body', [$u['id'], $part, new SyncBlob($bytes)]);
            $this->db->query('UPDATE sync_uploads SET size=size-?+? WHERE id=?', [$old, strlen($bytes), $u['id']]);
            return (int)$u['id'];
        });
        unset($bytes, $in);
        $got = array_map(static fn($r) => (int)$r['idx'], $this->db->rows('SELECT idx FROM sync_parts WHERE upload=? ORDER BY idx', [$upload]));
        $have = count($got);
        // `missing` lets a client whose upload was cut off resume with only the parts the relay lacks (contract 8.4.1).
        if ($have < $parts) return ['complete' => false, 'received' => $have, 'missing' => array_values(array_diff(range(0, $parts - 1), $got)), 'kept' => false];
        try {
            $size = (int)$this->db->one('SELECT size FROM sync_uploads WHERE id=?', [$upload])['size'];
            Fault::check($size <= $this->limits['snapshot_bytes'], 'too_large', 413);
            $source = function () use ($upload): \Generator {
                for ($i = 0, $n = (int)$this->db->one('SELECT parts FROM sync_uploads WHERE id=?', [$upload])['parts']; $i < $n; $i++) {
                    yield (string)$this->db->one('SELECT body FROM sync_parts WHERE upload=? AND idx=?', [$upload, $i])['body'];
                }
            };
            $digest = hash_init('sha256');
            foreach ($source() as $chunk) hash_update($digest, $chunk);
            Fault::check(hash_equals($sha, hash_final($digest)), 'bad_envelope');
            $env = SyncEnvelope::parse($source);
            Fault::check($env['type'] === 's' && $env['group'] === $group['gid'] && $env['device'] === $device && SyncEnvelope::verify($env, $actor['sign_pub']), 'bad_envelope');
            $next = (int)$this->db->one('SELECT next_cursor FROM sync_groups WHERE id=?', [$group['id']])['next_cursor'];
            Fault::check($cursor >= 0 && $cursor < $next, 'invalid_cursor');
        } catch (Fault $e) {
            $this->db->atomic(fn() => self::dropUpload($this->db, $upload));
            throw $e;
        }
        $kept = $this->db->atomic(function () use ($group, $upload, $cursor) {
            Fault::check($this->db->one('SELECT 1 FROM sync_uploads WHERE id=? AND done=0', [$upload]), 'busy', 503);
            $cur = $this->db->one('SELECT s.upload,u.cursor,d.revoked FROM sync_snapshots s JOIN sync_uploads u ON u.id=s.upload
                LEFT JOIN sync_devices d ON d.grp=s.grp AND d.device=u.device WHERE s.grp=?', [$group['id']]);
            // An older snapshot never replaces a newer one of an active author (equal cursors replace).
            if ($cur && $cursor < (int)$cur['cursor'] && (int)($cur['revoked'] ?? 1) === 0) {
                self::dropUpload($this->db, $upload);
                return false;
            }
            $this->db->query('UPDATE sync_uploads SET done=1,done_ms=? WHERE id=?', [$this->now(), $upload]);
            $this->db->query('INSERT INTO sync_snapshots(grp,upload) VALUES(?,?) ON CONFLICT(grp) DO UPDATE SET upload=excluded.upload', [$group['id'], $upload]);
            if ($cur) self::dropUpload($this->db, (int)$cur['upload']);
            return true;
        });
        return ['complete' => true, 'received' => $have, 'missing' => [], 'kept' => $kept];
    }

    private function getSnapshot(array $group, array $in): array
    {
        $s = $this->db->one('SELECT u.id,u.device,u.cursor,u.parts,u.size,u.sha256 FROM sync_snapshots s JOIN sync_uploads u ON u.id=s.upload WHERE s.grp=?', [$group['id']]);
        $author = $s ? $this->db->one('SELECT revoked FROM sync_devices WHERE grp=? AND device=?', [$group['id'], $s['device']]) : null;
        if (!$s || !$author || (int)$author['revoked'] === 1) return ['snapshot' => null, 'cursor' => null];
        $meta = ['cursor' => (int)$s['cursor'], 'parts' => (int)$s['parts'], 'bytes' => (int)$s['size'], 'sha256' => $s['sha256']];
        if (array_key_exists('part', $in)) {
            $part = $in['part'];
            Fault::check(is_int($part) && $part >= 0 && $part < (int)$s['parts'], 'invalid_input');
        } else {
            // The v1 package reads the whole snapshot in one answer; a multi-part one does not fit and must be fetched by part.
            if ((int)$s['parts'] > 1) throw new Fault('too_large', 413, $meta);
            $part = 0;
        }
        $body = (string)$this->db->one('SELECT body FROM sync_parts WHERE upload=? AND idx=?', [$s['id'], $part])['body'];
        $this->bytesOut += strlen($body);
        return ['snapshot' => SyncEnvelope::b64u($body)] + $meta + ['part' => $part];
    }

    // ----- pairing (unsigned, contract 6.5) -------------------------------------------------------------------------

    private function pairInput(array $in): array
    {
        $rv = $in['rendezvous'] ?? null;
        $slot = $in['slot'] ?? null;
        Fault::check(SyncEnvelope::isId($rv) && in_array($slot, ['req', 'acc'], true), 'invalid_pairing');
        return [$rv, $slot];
    }

    private function pairClientLimit(): void
    {
        $key = $this->ctx['installation'];
        $this->limit('pair-client', $key !== '' ? 'k/'.hash('sha256', $key) : 'ip/'.$this->ctx['ip'], $this->limits['pair_client_per_minute']);
    }

    private function pairPost(array $in): array
    {
        [$rv, $slot] = $this->pairInput($in);
        $box = SyncEnvelope::unb64u($in['box'] ?? null);
        Fault::check($box !== null && strlen($box) <= $this->limits['pair_box_bytes'], 'invalid_pairing');
        $this->limit('pair', $rv, $this->limits['pair_per_minute']);
        $this->pairClientLimit();
        $now = $this->now();
        $this->db->atomic(function () use ($rv, $slot, $box, $now) {
            $this->db->query('DELETE FROM sync_pairs WHERE at<?', [$now - $this->limits['pair_ttl_ms']]);
            $live = (int)$this->db->one('SELECT count(*) n FROM sync_pairs WHERE pid=? AND app=?', [$this->pid, $this->space])['n'];
            if ($live >= $this->limits['pair_slots']) throw new Fault('rate_limited', 429, ['retry_after' => intdiv($this->limits['pair_ttl_ms'], 1000)]);
            // Write-once: the primary key decides, so of two racing writers exactly one wins.
            $won = $this->db->query('INSERT OR IGNORE INTO sync_pairs(pid,app,rendezvous,slot,box,at) VALUES(?,?,?,?,?,?)',
                [$this->pid, $this->space, $rv, $slot, new SyncBlob($box), $now])->rowCount();
            Fault::check($won === 1, 'pairing_slot_used', 409);
        });
        return [];
    }

    private function pairGet(array $in): array
    {
        [$rv, $slot] = $this->pairInput($in);
        $this->limit('pair-get', $rv, $this->limits['pair_get_per_minute']);
        $now = $this->now();
        $box = $this->db->atomic(function () use ($rv, $slot, $now) {
            $row = $this->db->one('SELECT box FROM sync_pairs WHERE pid=? AND app=? AND rendezvous=? AND slot=? AND at>=?',
                [$this->pid, $this->space, $rv, $slot, $now - $this->limits['pair_ttl_ms']]);
            if (!$row) return null;
            // The answer is read once: of two racing readers only the one whose delete removed the row gets it.
            if ($slot === 'acc') {
                $gone = $this->db->query('DELETE FROM sync_pairs WHERE pid=? AND app=? AND rendezvous=? AND slot=?', [$this->pid, $this->space, $rv, $slot])->rowCount();
                if ($gone !== 1) return null;
            }
            return (string)$row['box'];
        });
        if ($box !== null) $this->bytesOut += strlen($box);
        return ['box' => $box === null ? null : SyncEnvelope::b64u($box)];
    }

    // ----- owner and maintenance ------------------------------------------------------------------------------------

    /** Deletes a whole group: mailbox, devices, snapshots and uploads (owner "delete sync group", contract 8.4). */
    public static function deleteGroup(SyncDb $db, int $id): void
    {
        $db->atomic(function () use ($db, $id) {
            foreach ($db->rows('SELECT id FROM sync_uploads WHERE grp=?', [$id]) as $u) self::dropUpload($db, (int)$u['id']);
            $db->query('DELETE FROM sync_snapshots WHERE grp=?', [$id]);
            $db->query('DELETE FROM sync_entries WHERE grp=?', [$id]);
            $db->query('DELETE FROM sync_keys WHERE grp=?', [$id]);
            $db->query('DELETE FROM sync_devices WHERE grp=?', [$id]);
            $db->query('DELETE FROM sync_groups WHERE id=?', [$id]);
        });
    }

    /**
     * Idempotent maintenance (docs/SYNC_RELAY.md "Purge"): retention expiry with the floor raised, expired pairing slots and nonces,
     * abandoned snapshot uploads, groups of apps that no longer exist, old usage rows, then gives space back to the disk.
     * Bounded per call; running it again continues where it stopped. $appExists answers from the console database; when it throws,
     * no group is deleted.
     * @param callable(string,string):bool|null $appExists
     * @return array<string,int> what was removed
     */
    public static function purge(SyncDb $db, int $nowMs, ?callable $appExists = null, int $budget = 5000): array
    {
        $done = ['entries' => 0, 'pairs' => 0, 'nonces' => 0, 'uploads' => 0, 'groups' => 0, 'usage' => 0, 'links' => 0];
        $limit=max(1,min(5000,$budget));
        $budget=$limit;
        $page=min(50,$limit);
        $cursor=(int)$db->meta('purge_group');
        $groups=$db->rows('SELECT id,pid,app FROM sync_groups WHERE id>? ORDER BY id LIMIT ?',[$cursor,$page]);
        // Resolve this page before destructive work. A console error aborts the page.
        $exists=[];
        if ($appExists) {
            $after=(int)$db->meta('purge_link');
            $links=$db->rows('SELECT rowid AS pos,pid,app,host FROM sync_links WHERE rowid>? ORDER BY rowid LIMIT ?',[$after,$page]);
            foreach ([...$groups,...$links] as $row) {
                foreach (array_unique([$row['app'],$row['host']??$row['app']]) as $slug) {
                    $exists[$row['pid']][$slug]??=$appExists($row['pid'],$slug);
                }
            }
        }
        $visited=0;
        foreach ($groups as $g) {
            if ($budget<=0) break;
            $visited++;
            $cursor=(int)$g['id'];
            if ($appExists && !$exists[$g['pid']][$g['app']]) {
                self::deleteGroup($db,$cursor);
                $done['groups']++;
                if (!$db->one('SELECT 1 FROM sync_groups WHERE pid=? AND app=? LIMIT 1',[$g['pid'],$g['app']])) {
                    $db->query('DELETE FROM sync_settings WHERE pid=? AND app=?',[$g['pid'],$g['app']]);
                    $db->query('DELETE FROM sync_pairs WHERE pid=? AND app=?',[$g['pid'],$g['app']]);
                }
                continue;
            }
            $cut = $nowMs - self::settings($db, $g['pid'], $g['app'])['retention_days'] * 86400000;
            $n = $db->atomic(function () use ($db, $g, $cut, $budget) {
                $rows = $db->rows('SELECT cursor,size FROM sync_entries WHERE grp=? AND at<? ORDER BY cursor LIMIT ?', [$g['id'], $cut, $budget]);
                if (!$rows) return 0;
                $top = (int)end($rows)['cursor'];
                $bytes = array_sum(array_map(static fn($r) => (int)$r['size'], $rows));
                $db->query('DELETE FROM sync_entries WHERE grp=? AND at<? AND cursor<=?', [$g['id'], $cut, $top]);
                // Entries are appended in time order, so everything up to the newest dropped cursor is gone: that is the new floor.
                $db->query('UPDATE sync_groups SET floor=max(floor,?),used_bytes=max(0,used_bytes-?) WHERE id=?', [$top, $bytes, $g['id']]);
                return count($rows);
            });
            $done['entries'] += $n;
            $budget -= $n;
        }
        $db->meta('purge_group',(string)($visited===count($groups) && $visited<$page ? 0 : $cursor));
        $done['visited']=$visited;
        foreach (['pairs'=>self::DEFAULTS['pair_ttl_ms'],'nonces'=>self::DEFAULTS['nonce_ttl_ms']] as $table=>$ttl) {
            $done[$table]=$db->query("DELETE FROM sync_$table WHERE rowid IN (SELECT rowid FROM sync_$table WHERE at<? LIMIT ?)",[$nowMs-$ttl,$limit])->rowCount();
        }
        foreach ($db->rows('SELECT id FROM sync_uploads WHERE done=0 AND started<? LIMIT ?', [$nowMs - 3600000,$page]) as $u) {
            $db->atomic(fn() => self::dropUpload($db, (int)$u['id']));
            $done['uploads']++;
        }
        if ($appExists !== null) {
            foreach ($links as $l) {
                $after=(int)$l['pos'];
                $guest = $exists[$l['pid']][$l['app']];
                if ($guest && $exists[$l['pid']][$l['host']]) continue;
                $db->atomic(function () use ($db, $l, $guest, $nowMs, $page, &$done) {
                    if (!$guest) {
                        $devices=$db->rows('SELECT d.grp,d.device FROM sync_devices d JOIN sync_groups g ON g.id=d.grp WHERE g.pid=? AND g.app=? AND d.origin=? AND d.revoked=0 LIMIT ?',
                            [$l['pid'], $l['host'], $l['app'],$page]);
                        foreach ($devices as $d) self::tombstone($db, (int)$d['grp'], $d['device'], $nowMs);
                        if (count($devices)===$page) return;
                    }
                    $db->query('DELETE FROM sync_links WHERE pid=? AND app=?', [$l['pid'], $l['app']]);
                    $done['links']++;
                });
            }
            $db->meta('purge_link',(string)(count($links)<$page ? 0 : $after));
        }
        foreach (['usage'=>90,'counters'=>2] as $table=>$days) {
            $done[$table]=$db->query("DELETE FROM sync_$table WHERE rowid IN (SELECT rowid FROM sync_$table WHERE day<? LIMIT ?)",
                [gmdate('Y-m-d',intdiv($nowMs,1000)-$days*86400),$limit])->rowCount();
        }
        $db->shrink();
        $db->meta('last_purge_ms', (string)$nowMs);
        return $done;
    }
}
