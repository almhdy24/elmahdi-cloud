<?php

declare(strict_types=1);
namespace App\Cloud;

use PDO;

final class Store implements Db
{
    /** Ceiling of one SQLite data store in bytes. null keeps the historic 10240 pages (40 MiB); StorageBudget::apply raises it when the owner turns the budget on. */
    public static ?int $maxBytes = null;
    private PDO $db;
    public function __construct(public readonly string $path, bool $create = false)
    {
        Fault::check($create ? !file_exists($path) : is_file($path), 'store_missing', 503);
        $this->db = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->db->exec('PRAGMA busy_timeout=750; PRAGMA foreign_keys=ON');
        $pages = self::$maxBytes === null ? 10240 : max(10240, intdiv(self::$maxBytes, max(512, (int)$this->db->query('PRAGMA page_size')->fetchColumn())));
        $this->db->exec('PRAGMA max_page_count='.$pages);
        if (!$create) {
            Fault::check($this->one('PRAGMA user_version')['user_version'] === 1, 'invalid_store', 503);
        }
    }

    public static function init(string $path, string $schema): self
    {
        $store = new self($path, true);
        $store->atomic(fn() => $store->db->exec(file_get_contents(__DIR__.'/'.$schema.'.sql')));
        chmod($path, 0600);
        return $store;
    }

    public function query(string $sql, array $values = []): \PDOStatement
    {
        $s = $this->db->prepare($sql);
        $s->execute($values);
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
        return (bool)$this->one("SELECT 1 FROM pragma_table_info(?) WHERE name=?", [$table, $column]);
    }

    public function check(): string
    {
        return (string)$this->one('PRAGMA quick_check')['quick_check'];
    }

    public function snapshot(string $to): void
    {
        Fault::check(!file_exists($to), 'backup_exists', 409);
        $this->query('VACUUM INTO ?', [$to]);
        chmod($to, 0600);
        $test = new self($to);
        Fault::check($test->one('PRAGMA integrity_check')['integrity_check'] === 'ok', 'backup_failed', 503);
    }
}
