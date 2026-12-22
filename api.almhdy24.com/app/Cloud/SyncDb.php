<?php

declare(strict_types=1);
namespace App\Cloud;

use PDO;

/**
 * The sync relay's own SQLite file, `sync.sqlite` beside the control database (docs/SYNC_RELAY.md).
 *
 * Why a separate file: the mailbox holds sealed envelopes (up to 256 MiB per group), which must not bloat the MySQL console
 * database or the per-environment stores, and must never be rolled back by an environment restore (the relay must not
 * rewind a group). Every table is prefixed `sync_`. Migrations are additive and numbered by `PRAGMA user_version`;
 * each runs in one transaction and is safe to run again. Nothing else in the platform reads or writes this file.
 */
final class SyncDb implements Db
{
    public const FILE = 'sync.sqlite';

    /** version => statements. Never edit a shipped entry; add the next number. */
    private const MIGRATIONS = [
        1 => [
            'CREATE TABLE IF NOT EXISTS sync_groups(id INTEGER PRIMARY KEY,pid TEXT NOT NULL,app TEXT NOT NULL,gid TEXT NOT NULL,created INTEGER NOT NULL,
                next_cursor INTEGER NOT NULL DEFAULT 1,floor INTEGER NOT NULL DEFAULT 0,used_bytes INTEGER NOT NULL DEFAULT 0,last_ms INTEGER NOT NULL DEFAULT 0,UNIQUE(pid,app,gid))',
            'CREATE TABLE IF NOT EXISTS sync_devices(grp INTEGER NOT NULL,device TEXT NOT NULL,sign_pub BLOB NOT NULL,platform TEXT NOT NULL,admin INTEGER NOT NULL,
                revoked INTEGER NOT NULL DEFAULT 0,revoked_at INTEGER,ack_cursor INTEGER NOT NULL DEFAULT 0,last_seen_ms INTEGER NOT NULL DEFAULT 0,created INTEGER NOT NULL,PRIMARY KEY(grp,device))',
            'CREATE TABLE IF NOT EXISTS sync_entries(grp INTEGER NOT NULL,cursor INTEGER NOT NULL,replica TEXT NOT NULL,seq INTEGER NOT NULL,device TEXT NOT NULL,
                hash TEXT NOT NULL,size INTEGER NOT NULL,at INTEGER NOT NULL,body BLOB NOT NULL,PRIMARY KEY(grp,cursor))',
            'CREATE UNIQUE INDEX IF NOT EXISTS sync_entries_position ON sync_entries(grp,replica,seq)',
            'CREATE INDEX IF NOT EXISTS sync_entries_age ON sync_entries(grp,at)',
            'CREATE TABLE IF NOT EXISTS sync_uploads(id INTEGER PRIMARY KEY,grp INTEGER NOT NULL,device TEXT NOT NULL,sha256 TEXT NOT NULL,cursor INTEGER NOT NULL,
                parts INTEGER NOT NULL,size INTEGER NOT NULL DEFAULT 0,started INTEGER NOT NULL,done INTEGER NOT NULL DEFAULT 0)',
            'CREATE INDEX IF NOT EXISTS sync_uploads_group ON sync_uploads(grp,device)',
            'CREATE TABLE IF NOT EXISTS sync_parts(upload INTEGER NOT NULL,idx INTEGER NOT NULL,body BLOB NOT NULL,PRIMARY KEY(upload,idx))',
            'CREATE TABLE IF NOT EXISTS sync_snapshots(grp INTEGER PRIMARY KEY,upload INTEGER NOT NULL)',
            'CREATE TABLE IF NOT EXISTS sync_pairs(pid TEXT NOT NULL,app TEXT NOT NULL,rendezvous TEXT NOT NULL,slot TEXT NOT NULL,box BLOB NOT NULL,at INTEGER NOT NULL,
                PRIMARY KEY(pid,app,rendezvous,slot))',
            'CREATE INDEX IF NOT EXISTS sync_pairs_age ON sync_pairs(at)',
            'CREATE TABLE IF NOT EXISTS sync_nonces(scope TEXT NOT NULL,device TEXT NOT NULL,nonce TEXT NOT NULL,at INTEGER NOT NULL,PRIMARY KEY(scope,device,nonce))',
            'CREATE INDEX IF NOT EXISTS sync_nonces_age ON sync_nonces(at)',
            'CREATE TABLE IF NOT EXISTS sync_settings(pid TEXT NOT NULL,app TEXT NOT NULL,retention_days INTEGER NOT NULL,group_quota_mb INTEGER NOT NULL,
                app_quota_mb INTEGER NOT NULL,updated INTEGER NOT NULL,PRIMARY KEY(pid,app))',
            'CREATE TABLE IF NOT EXISTS sync_usage(pid TEXT NOT NULL,app TEXT NOT NULL,day TEXT NOT NULL,requests INTEGER NOT NULL DEFAULT 0,errors INTEGER NOT NULL DEFAULT 0,
                bytes_in INTEGER NOT NULL DEFAULT 0,bytes_out INTEGER NOT NULL DEFAULT 0,PRIMARY KEY(pid,app,day))',
            'CREATE TABLE IF NOT EXISTS sync_counters(bucket TEXT NOT NULL,day TEXT NOT NULL,n INTEGER NOT NULL,PRIMARY KEY(bucket,day))',
            'CREATE TABLE IF NOT EXISTS sync_meta(key TEXT PRIMARY KEY,value TEXT NOT NULL)',
        ],
        // Contract rc.2: sync links (one space for two apps of one environment), origin app and licence stamp per device,
        // key deliveries. ALTER ... ADD COLUMN is skipped when the column exists (see migrate()), so a re-run is a no-op.
        2 => [
            'CREATE TABLE IF NOT EXISTS sync_links(pid TEXT NOT NULL,app TEXT NOT NULL,host TEXT NOT NULL,created INTEGER NOT NULL,PRIMARY KEY(pid,app))',
            'CREATE INDEX IF NOT EXISTS sync_links_host ON sync_links(pid,host)',
            'CREATE TABLE IF NOT EXISTS sync_keys(grp INTEGER NOT NULL,device TEXT NOT NULL,box BLOB NOT NULL,at INTEGER NOT NULL,PRIMARY KEY(grp,device))',
            'ALTER TABLE sync_devices ADD COLUMN origin TEXT',
            'ALTER TABLE sync_devices ADD COLUMN licence_ms INTEGER NOT NULL DEFAULT 0',
            // When a snapshot was kept (snapshot_wanted after a day). Older kept snapshots count as stale (0): devices refresh them.
            'ALTER TABLE sync_uploads ADD COLUMN done_ms INTEGER NOT NULL DEFAULT 0',
            // Before links existed every device came through the app of its group.
            'UPDATE sync_devices SET origin=(SELECT g.app FROM sync_groups g WHERE g.id=sync_devices.grp) WHERE origin IS NULL',
        ],
    ];

    private PDO $db;

    public function __construct(public readonly string $path)
    {
        $fresh = !is_file($path);
        try {
            $this->db = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } catch (\PDOException) {
            throw new Fault('unavailable', 503);
        }
        if ($fresh) {
            @chmod($path, 0600);
            // Must precede the first table: deleted pages can then be handed back to the disk by the purge.
            $this->db->exec('PRAGMA auto_vacuum=INCREMENTAL');
        }
        $this->db->exec('PRAGMA busy_timeout=5000; PRAGMA foreign_keys=OFF; PRAGMA secure_delete=ON');
        $this->migrate();
        if ($fresh) @chmod($path, 0600);
    }

    public static function open(string $root): self
    {
        return new self($root.self::FILE);
    }

    public static function latest(): int
    {
        return max(array_keys(self::MIGRATIONS));
    }

    public function version(): int
    {
        return (int)$this->db->query('PRAGMA user_version')->fetchColumn();
    }

    /** Applies every missing migration. Idempotent: a second run, or a run racing another worker, changes nothing. */
    public function migrate(): void
    {
        if ($this->version() >= self::latest()) return;
        foreach (self::MIGRATIONS as $n => $statements) {
            $this->atomic(function () use ($n, $statements) {
                if ($this->version() >= $n) return;
                foreach ($statements as $sql) {
                    if (preg_match('/^ALTER TABLE (\w+) ADD COLUMN (\w+)/', $sql, $m) === 1 && $this->hasColumn($m[1], $m[2])) continue;
                    $this->db->exec($sql);
                }
                $this->db->exec('PRAGMA user_version='.(int)$n);
            });
        }
    }

    public function query(string $sql, array $values = []): \PDOStatement
    {
        $s = $this->db->prepare($sql);
        foreach (array_values($values) as $i => $v) {
            if ($v instanceof SyncBlob) $s->bindValue($i + 1, $v->bytes, PDO::PARAM_LOB);
            else $s->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
        }
        $s->execute();
        return $s;
    }

    public function rows(string $sql, array $values = []): array
    {
        return $this->query($sql, $values)->fetchAll();
    }

    public function one(string $sql, array $values = []): ?array
    {
        return $this->query($sql, $values)->fetch() ?: null;
    }

    public function atomic(callable $work): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $out = $work();
            $this->db->exec('COMMIT');
            return $out;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function has(string $kind, string $name): bool
    {
        return (bool)$this->one('SELECT 1 FROM sqlite_master WHERE type=? AND name=?', [$kind === 'index' ? 'index' : 'table', $name]);
    }

    public function hasColumn(string $table, string $column): bool
    {
        return (bool)$this->one('SELECT 1 FROM pragma_table_info(?) WHERE name=?', [$table, $column]);
    }

    public function check(): string
    {
        return (string)$this->one('PRAGMA quick_check')['quick_check'];
    }

    /** Gives freed pages back to the file system, a bounded number per call. */
    public function shrink(int $pages = 2048): void
    {
        $this->db->exec('PRAGMA incremental_vacuum('.max(1, $pages).')');
    }

    public function meta(string $key, ?string $value = null): ?string
    {
        if ($value !== null) {
            $this->query('INSERT INTO sync_meta(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', [$key, $value]);
            return $value;
        }
        return $this->one('SELECT value FROM sync_meta WHERE key=?', [$key])['value'] ?? null;
    }

    /** One request of an app, counted by size and outcome only (never content). */
    public function usage(string $pid, string $app, int $in, int $out, bool $failed): void
    {
        $this->query('INSERT INTO sync_usage(pid,app,day,requests,errors,bytes_in,bytes_out) VALUES(?,?,?,1,?,?,?)
            ON CONFLICT(pid,app,day) DO UPDATE SET requests=requests+1,errors=errors+excluded.errors,bytes_in=bytes_in+excluded.bytes_in,bytes_out=bytes_out+excluded.bytes_out',
            [$pid, $app, gmdate('Y-m-d'), (int)$failed, $in, $out]);
    }
}

