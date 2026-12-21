<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Transparent storage budget for the files an app keeps on the hosting disk ("Local" storage).
 *
 * Until the owner turns the budget on, nothing changes: an app's Local limit and an environment's quota stay capped at LEGACY_MAX
 * (20 MiB), exactly as before. When it is on, the ceiling is computed from numbers the owner entered and from what was measured:
 *
 *   pool    = floor((quota - reserved) * share / 100)                       MiB the app files of the whole installation may use
 *   app max = pool - (sum of the Local limits already granted to the other apps)
 *
 * quota is typed by the owner (a shared host does not expose the real quota), reserved is the larger of the owner's number and an
 * automatic one (everything that is not an app file in the last disk measurement, with backups assumed to grow to SLOTS copies of
 * the data, plus 10 %, plus the external usage the owner entered). Limits are only checked when they change, so existing limits
 * are never touched. Real free space on the partition is a separate guard: below the safety margin uploads are refused.
 */
final class StorageBudget
{
    public const LEGACY_MAX = 20;
    public const MIB = 1048576;
    /** Backup copies kept per environment: three backups and one pre-restore copy. Each is a full copy of the data store. */
    public const SLOTS = 4;
    /** Room for documents and accounts next to the files inside one SQLite data store. */
    public const STORE_EXTRA_MB = 40;

    /** Uploads are refused when the partition has less than this many bytes free (0 = off). Set per request by apply(). */
    public static int $marginBytes = 0;
    /** Tests only: replaces disk_free_space. */
    public static ?\Closure $freeProbe = null;

    public function __construct(private Db $db, private string $root = '') {}

    public static function defaults(): array
    {
        return ['enabled' => false, 'quota_mb' => null, 'reserve_mb' => null, 'share_pct' => 67, 'margin_mb' => 100, 'version' => 0];
    }

    public static function install(Db $db): void
    {
        if ($db->has('table', 'storage_budget') && $db->has('table', 'app_local_limit')) return;
        $db->query('CREATE TABLE IF NOT EXISTS storage_budget(id INTEGER PRIMARY KEY CHECK(id=1),enabled INTEGER NOT NULL,quota_mb INTEGER,reserve_mb INTEGER,share_pct INTEGER NOT NULL,margin_mb INTEGER NOT NULL,version INTEGER NOT NULL,updated INTEGER NOT NULL)');
        $db->query('CREATE TABLE IF NOT EXISTS app_local_limit(pid TEXT NOT NULL,app TEXT NOT NULL,mb INTEGER NOT NULL CHECK(mb>=0),PRIMARY KEY(pid,app))');
        $ready = $db->has('table', 'storage_budget') && $db->has('table', 'app_local_limit');
        Fault::check($ready, 'budget_schema_outdated', 409);   // MySQL: run migrations/2026-12-22-storage-budget.mysql.sql
    }

    /** [select expression, join] giving the effective Local limit of an app: the large-limit table first, then app_storage. */
    public static function limitSql(Db $db): array
    {
        return $db->has('table', 'app_local_limit')
            ? ['COALESCE(e.mb,s.local_mb) local_mb', ' LEFT JOIN app_local_limit e ON e.pid=a.pid AND e.app=a.slug']
            : ['s.local_mb', ''];
    }

    public function settings(): array
    {
        if (!$this->db->has('table', 'storage_budget')) return self::defaults();
        $r = $this->db->one('SELECT enabled,quota_mb,reserve_mb,share_pct,margin_mb,version FROM storage_budget WHERE id=1');
        return $r ? ['enabled' => (bool)$r['enabled'], 'quota_mb' => $r['quota_mb'] === null ? null : (int)$r['quota_mb'],
            'reserve_mb' => $r['reserve_mb'] === null ? null : (int)$r['reserve_mb'], 'share_pct' => (int)$r['share_pct'],
            'margin_mb' => (int)$r['margin_mb'], 'version' => (int)$r['version']] : self::defaults();
    }

    /** The owner's hosting size from Usage and disk (the same number), used when the budget has none of its own. */
    private function diskSettings(): array
    {
        if (!$this->db->has('table', 'disk_settings')) return ['budget_mb' => null, 'external_mb' => 0];
        $r = $this->db->one('SELECT budget_mb,external_mb FROM disk_settings WHERE id=1');
        return $r ? ['budget_mb' => (int)$r['budget_mb'], 'external_mb' => (int)$r['external_mb']] : ['budget_mb' => null, 'external_mb' => 0];
    }

    /** Numbers from the last disk measurement (never triggers one), or null. */
    private function measured(): ?array
    {
        if (!$this->db->has('table', 'disk_cache')) return null;
        $row = $this->db->one('SELECT measured_at,snapshot FROM disk_cache WHERE id=1');
        if (!$row) return null;
        $s = json_decode((string)$row['snapshot'], true);
        if (!is_array($s) || !isset($s['categories'])) return null;
        $by = [];
        foreach ($s['categories'] as $c) $by[(string)($c['key'] ?? '')] = (int)($c['bytes'] ?? 0);
        return ['at' => (int)$row['measured_at'], 'partial' => !empty($s['partial']), 'files' => $by['files'] ?? 0, 'database' => $by['database'] ?? 0,
            'backups' => $by['backups'] ?? 0, 'other' => ($by['mail'] ?? 0) + ($by['analytics'] ?? 0) + ($by['logs'] ?? 0) + ($by['system'] ?? 0),
            'total' => (int)($s['local_bytes'] ?? 0)];
    }

    /**
     * The whole calculation, with no I/O (tested directly).
     * @param array $s settings  @param ?array $m measurement  @param int $granted sum of all Local limits  @param int $own limit of the app being edited
     */
    public static function calc(array $s, ?int $diskQuota, int $externalMb, ?array $m, int $granted, int $own = 0): array
    {
        $quota = $s['quota_mb'] ?? $diskQuota;
        $out = ['enabled' => (bool)$s['enabled'], 'quota_mb' => $quota, 'share_pct' => (int)$s['share_pct'], 'margin_mb' => (int)$s['margin_mb'],
            'reserve_manual_mb' => $s['reserve_mb'], 'reserve_auto_mb' => null, 'reserve_mb' => null, 'pool_mb' => null, 'granted_mb' => $granted,
            'app_max_mb' => self::LEGACY_MAX, 'env_quota_max_mb' => self::LEGACY_MAX, 'reason' => 'legacy', 'backups_worst_mb' => null];
        if (!$s['enabled']) return $out;
        if ($quota === null || $quota < 1) return ['reason' => 'no_quota'] + $out;
        $auto = null;
        if ($m !== null) {
            $data = $m['files'] + $m['database'];
            $backups = max($m['backups'], self::SLOTS * $data);
            $auto = (int)ceil(($m['database'] + $m['other'] + $backups) * 1.10 / self::MIB) + $externalMb;
            $out['backups_worst_mb'] = (int)ceil(self::SLOTS * $data / self::MIB);
        }
        $manual = $s['reserve_mb'];
        if ($manual === null && $auto === null) return ['reason' => 'no_measurement'] + $out;
        $reserve = max($manual ?? 0, $auto ?? 0);
        $pool = max(0, (int)floor(($quota - $reserve) * $s['share_pct'] / 100));
        return ['reserve_auto_mb' => $auto, 'reserve_mb' => $reserve, 'pool_mb' => $pool, 'reason' => 'budget',
            'app_max_mb' => max(0, $pool - max(0, $granted - $own)), 'env_quota_max_mb' => max(1, $pool)] + $out;
    }

    /** Sum of the Local limits of every app that may use Local storage, optionally leaving one app out. */
    public function granted(?string $pid = null, ?string $slug = null): int
    {
        [$expr, $join] = self::limitSql($this->db);
        $sum = 0;
        foreach ($this->db->rows("SELECT a.pid,a.slug,a.scopes,s.allowed_backends,s.default_storage,$expr FROM apps a LEFT JOIN app_storage s ON s.pid=a.pid AND s.app=a.slug$join") as $row) {
            if ($row['pid'] === $pid && $row['slug'] === $slug) continue;
            $d = StoragePolicy::decode($row);
            if (in_array('local', $d['allowed_backends'] ?? [], true)) $sum += (int)$d['local_mb'];
        }
        return $sum;
    }

    private function figures(int $own = 0, ?string $pid = null, ?string $slug = null): array
    {
        $d = $this->diskSettings();
        return self::calc($this->settings(), $d['budget_mb'], $d['external_mb'], $this->measured(), $this->granted($pid, $slug), $own);
    }

    /** Highest Local limit this app may be given now (20 while the budget is off). */
    public function appMax(string $pid, string $slug): int
    {
        return $this->figures(0, $pid, $slug)['app_max_mb'];
    }

    /** Highest environment quota that may be set now. */
    public function envQuotaMax(): int
    {
        return $this->figures()['env_quota_max_mb'];
    }

    /** The limit an app has today, or null when it has no row yet. */
    public function currentLimit(string $pid, string $slug): ?int
    {
        [$expr, $join] = self::limitSql($this->db);
        $r = $this->db->one("SELECT $expr FROM apps a LEFT JOIN app_storage s ON s.pid=a.pid AND s.app=a.slug$join WHERE a.pid=? AND a.slug=?", [$pid, $slug]);
        return $r && $r['local_mb'] !== null ? (int)$r['local_mb'] : null;
    }

    /** Stores a Local limit. Up to 20 it lives in app_storage as before; above that app_storage keeps 20 and the large-limit table keeps the value. */
    public static function storeLimit(Db $db, string $pid, string $slug, int $mb): int
    {
        if ($mb > self::LEGACY_MAX) {
            self::install($db);
            $db->query('INSERT OR REPLACE INTO app_local_limit(pid,app,mb) VALUES(?,?,?)', [$pid, $slug, $mb]);
            return self::LEGACY_MAX;
        }
        if ($db->has('table', 'app_local_limit')) $db->query('DELETE FROM app_local_limit WHERE pid=? AND app=?', [$pid, $slug]);
        return $mb;
    }

    public function save(string $pid, array $in): array
    {
        Fault::check(!array_diff(array_keys($in), ['project', 'env', 'version', 'enabled', 'quota_mb', 'reserve_mb', 'share_pct', 'margin_mb']), 'invalid_input');
        $int = static fn(mixed $v, int $min, int $max, bool $null = false): ?int => $null && $v === null ? null
            : (is_int($v) && $v >= $min && $v <= $max ? $v : throw new Fault('invalid_budget'));
        Fault::check(is_bool($in['enabled'] ?? null), 'invalid_budget');
        $new = ['enabled' => $in['enabled'], 'quota_mb' => $int($in['quota_mb'] ?? null, 1, 1048576, true), 'reserve_mb' => $int($in['reserve_mb'] ?? null, 0, 1048576, true),
            'share_pct' => $int($in['share_pct'] ?? null, 10, 90), 'margin_mb' => $int($in['margin_mb'] ?? null, 0, 10240)];
        self::install($this->db);
        return $this->db->atomic(function () use ($pid, $in, $new) {
            $old = $this->settings();
            Fault::check(($in['version'] ?? null) === $old['version'], 'stale', 409);
            $quota = $new['quota_mb'] ?? $this->diskSettings()['budget_mb'];
            Fault::check(!$new['enabled'] || $quota !== null, 'quota_required');
            Fault::check($new['quota_mb'] === null || $new['reserve_mb'] === null || $new['reserve_mb'] < $new['quota_mb'], 'invalid_budget');
            $this->db->query('INSERT OR REPLACE INTO storage_budget(id,enabled,quota_mb,reserve_mb,share_pct,margin_mb,version,updated) VALUES(1,?,?,?,?,?,?,?)',
                [(int)$new['enabled'], $new['quota_mb'], $new['reserve_mb'], $new['share_pct'], $new['margin_mb'], $old['version'] + 1, time()]);
            $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)', [$pid, 'storage-budget-settings', time()]);
            return $this->summary($pid);
        });
    }

    /** Everything the console shows about the budget for one environment. */
    public function summary(string $pid): array
    {
        $s = $this->settings();
        $d = $this->diskSettings();
        $m = $this->measured();
        $f = self::calc($s, $d['budget_mb'], $d['external_mb'], $m, $this->granted());
        $apps = [];
        $rows = $this->db->rows('SELECT slug FROM apps WHERE pid=? ORDER BY slug', [$pid]);
        foreach ($rows as $r) $apps[$r['slug']] = $this->appMax($pid, $r['slug']);
        $free = $this->free();
        $warn = [];
        if ($f['enabled'] && $f['reason'] === 'no_quota') $warn[] = 'no_quota';
        if ($f['enabled'] && $f['reason'] === 'no_measurement') $warn[] = 'no_measurement';
        if ($m !== null && time() - $m['at'] > 7 * 86400) $warn[] = 'stale_measurement';
        if ($f['reason'] === 'budget') {
            if ($f['granted_mb'] > $f['pool_mb']) $warn[] = 'over_budget';
            elseif ($f['pool_mb'] > 0 && $f['granted_mb'] >= 0.9 * $f['pool_mb']) $warn[] = 'near_budget';
            if ($f['backups_worst_mb'] !== null && $f['quota_mb'] !== null && $f['granted_mb'] + $f['backups_worst_mb'] > $f['quota_mb']) $warn[] = 'backups_headroom';
        }
        if ($free['free_mb'] !== null && $s['margin_mb'] > 0 && $free['free_mb'] < $s['margin_mb']) $warn[] = 'free_low';
        return ['settings' => $s, 'figures' => $f, 'apps' => $apps, 'new_app_max_mb' => $f['reason'] === 'budget' ? max(0, $f['pool_mb'] - $f['granted_mb']) : self::LEGACY_MAX,
            'legacy_max_mb' => self::LEGACY_MAX, 'free_mb' => $free['free_mb'], 'disk_total_mb' => $free['total_mb'], 'measured_at' => $m['at'] ?? null,
            'external_mb' => $d['external_mb'], 'disk_quota_mb' => $d['budget_mb'], 'warnings' => $warn, 'slots' => self::SLOTS];
    }

    /** Real free space of the partition (not the hosting quota) in MiB, or null when PHP cannot tell. */
    private function free(): array
    {
        $dir = $this->root !== '' ? $this->root : sys_get_temp_dir();
        $free = self::$freeProbe ? (self::$freeProbe)($dir) : @disk_free_space($dir);
        $total = @disk_total_space($dir);
        return ['free_mb' => is_numeric($free) ? (int)floor($free / self::MIB) : null, 'total_mb' => is_numeric($total) ? (int)floor($total / self::MIB) : null];
    }

    /** Called once per request: switches on the safety margin and the larger data-store ceiling, but only when the budget is on. */
    public static function apply(Db $db): void
    {
        self::$marginBytes = 0;
        Store::$maxBytes = null;
        try {
            if (!$db->has('table', 'storage_budget')) return;
            $b = new self($db);
            $f = $b->figures();
            if (!$f['enabled'] || $f['reason'] !== 'budget') return;
            self::$marginBytes = $f['margin_mb'] * self::MIB;
            Store::$maxBytes = max(0, ($f['pool_mb'] + self::STORE_EXTRA_MB)) * self::MIB;
        } catch (\Throwable) {
            // The budget never breaks a request: without it the old limits apply.
        }
    }

    /** Refuses an upload when the partition would drop under the safety margin. */
    public static function checkFree(string $dir, int $size): void
    {
        if (self::$marginBytes <= 0) return;
        $free = self::$freeProbe ? (self::$freeProbe)($dir) : @disk_free_space($dir);
        if (is_numeric($free)) Fault::check($free - $size >= self::$marginBytes, 'disk_low', 507);
    }
}
