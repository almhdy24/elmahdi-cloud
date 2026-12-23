<?php

declare(strict_types=1);
namespace App\Cloud;

use PDO;

/**
 * The console (control) database on MySQL or MariaDB. Per-environment data stays in SQLite files.
 *
 * The console code was written in SQLite's dialect; `translate()` maps the handful of constructs that differ
 * (INSERT OR IGNORE/REPLACE, ON CONFLICT, rowid sub-selects, reserved words). Tables come from
 * control-mysql.sql, so the CREATE TABLE IF NOT EXISTS statements scattered through the code become no-ops.
 */
final class MysqlStore implements Db
{
    private PDO $db;
    private bool $inTransaction = false;
    private const LOCK = 'elmahdi-cloud-control';

    /** @param array{hostname:string,database:string,username:string,password:string,port?:int|string,socket?:string} $cfg */
    public function __construct(array $cfg, bool $requireSchema = true, private ?string $root = null)
    {
        $dsn = !empty($cfg['socket'])
            ? 'mysql:unix_socket='.$cfg['socket'].';dbname='.$cfg['database'].';charset=utf8mb4'
            : 'mysql:host='.$cfg['hostname'].';port='.(int)($cfg['port'] ?? 3306).';dbname='.$cfg['database'].';charset=utf8mb4';
        try {
            $this->db = new PDO($dsn, $cfg['username'], $cfg['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
                (class_exists('Pdo\\Mysql') ? \Pdo\Mysql::ATTR_FOUND_ROWS : PDO::MYSQL_ATTR_FOUND_ROWS) => true,   // rowCount() = matched rows, like SQLite
                PDO::ATTR_TIMEOUT => 5,
            ]);
            $this->db->exec("SET NAMES utf8mb4 COLLATE utf8mb4_bin, time_zone='+00:00', SESSION wait_timeout=60");
        } catch (\PDOException $e) {
            // Never put the DSN or the password in a message.
            throw new Fault('unavailable', 503);
        }
        if (!$requireSchema) return;
        $ok = $this->one('SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?', ['projects']);
        Fault::check($ok && $ok['n'] > 0, 'store_missing', 503);
    }

    /** Maps SQLite-dialect SQL used by the console code to MySQL/MariaDB. Public for tests. */
    public static function translate(string $sql): ?string
    {
        $t = trim($sql);
        if (preg_match('/^CREATE\s+(?:UNIQUE\s+)?(?:TABLE|INDEX)\s+IF\s+NOT\s+EXISTS/i', $t)) return null;   // schema is imported, not created at runtime
        $t = preg_replace('/^INSERT\s+OR\s+IGNORE\s+INTO/i', 'INSERT IGNORE INTO', $t);
        $t = preg_replace('/^INSERT\s+OR\s+REPLACE\s+INTO/i', 'REPLACE INTO', $t);
        if (preg_match('/ON\s+CONFLICT\s*\([^)]*\)\s*DO\s+UPDATE\s+SET/i', $t)) {
            $t = preg_replace('/ON\s+CONFLICT\s*\([^)]*\)\s*DO\s+UPDATE\s+SET/i', 'ON DUPLICATE KEY UPDATE', $t);
            $t = preg_replace('/\bexcluded\.(\w+)/', 'VALUES($1)', $t);
        }
        // DELETE FROM t WHERE rowid IN (SELECT rowid FROM t WHERE <cond> LIMIT n)  ->  DELETE FROM t WHERE <cond> LIMIT n
        $t = preg_replace('/DELETE\s+FROM\s+(\w+)\s+WHERE\s+rowid\s+IN\s*\(\s*SELECT\s+rowid\s+FROM\s+\1\s+WHERE\s+(.+?)\s+LIMIT\s+(\d+)\s*\)/is', 'DELETE FROM $1 WHERE $2 LIMIT $3', $t);
        // MySQL refuses LIMIT inside IN (...): wrap the sub-select in a derived table.
        $t = preg_replace('/\b(NOT\s+IN|IN)\s*\(\s*(SELECT\s+(\w+)\s+FROM\s+\w+\s+WHERE\s+.+?\s+LIMIT\s+\d+)\s*\)/is', '$1 (SELECT $3 FROM ($2) AS lim)', $t);
        // MySQL 8 has no CAST(x AS INTEGER) (MariaDB and SQLite do); SIGNED is accepted everywhere.
        $t = preg_replace('/\bAS\s+INTEGER\s*\)/i', 'AS SIGNED)', $t);
        $t = preg_replace('/,\s*rowid\s+DESC\b/i', '', $t);
        if (preg_match('/FROM\s+projects\b/i', $t)) $t = preg_replace('/ORDER\s+BY\s+rowid\b/i', 'ORDER BY project,env', $t);
        $t = preg_replace_callback("/\bGLOB\s+'([^']*)'/i", fn($m) => "LIKE '".str_replace('*', '%', addcslashes($m[1], '%_'))."'", $t);
        // Reserved words used as names.
        $t = preg_replace('/\b(FROM|JOIN|INTO|UPDATE|TABLE)(\s+)keys\b/i', '$1$2`keys`', $t);
        if (preg_match('/\bidempotency\b/i', $t)) $t = preg_replace('/\bkey\b/', '`key`', $t);
        return $t;
    }

    public function query(string $sql, array $values = []): \PDOStatement
    {
        $mysql = self::translate($sql);
        if ($mysql === null) return $this->db->query('SELECT 1');
        try {
            $st = $this->db->prepare($mysql);
            foreach (array_values($values) as $i => $v) {
                $st->bindValue($i + 1, $v, match (true) { is_int($v) => PDO::PARAM_INT, is_bool($v) => PDO::PARAM_BOOL, $v === null => PDO::PARAM_NULL, default => PDO::PARAM_STR });
            }
            $st->execute();
            return $st;
        } catch (\PDOException $e) {
            $code = (int)($e->errorInfo[1] ?? 0);
            if ($code===1205 && $this->root) Operations::count($this->root,'lock_timeouts');
            if (in_array($code, [1205, 1213, 2006, 2013], true)) throw new Fault('busy', 503);   // lock wait, deadlock, server gone
            throw $e;
        }
    }

    public function rows(string $sql, array $values = []): array
    {
        $st = $this->query($sql, $values);
        return $this->typed($st, $st->fetchAll());
    }

    public function one(string $sql, array $values = []): ?array
    {
        $st = $this->query($sql, $values);
        $row = $st->fetch();
        return $row ? $this->typed($st, [$row])[0] : null;
    }

    /** SUM() and AVG() come back from MySQL as DECIMAL strings; SQLite gives numbers, and the console code compares with ===. */
    private function typed(\PDOStatement $st, array $rows): array
    {
        $decimal = [];
        for ($i = 0, $n = $st->columnCount(); $i < $n; $i++) {
            $meta = $st->getColumnMeta($i);
            if ($meta && ($meta['native_type'] ?? '') === 'NEWDECIMAL') $decimal[] = $meta['name'];
        }
        if (!$decimal) return $rows;
        foreach ($rows as &$row) {
            foreach ($decimal as $name) {
                if (isset($row[$name]) && is_string($row[$name])) $row[$name] = preg_match('/^-?\d+$/D', $row[$name]) ? (int)$row[$name] : (float)$row[$name];
            }
        }
        return $rows;
    }

    /** One writer at a time, like SQLite's BEGIN IMMEDIATE: a named lock wraps the transaction. */
    public function atomic(callable $work): mixed
    {
        return $this->locked(self::LOCK, $work);
    }

    public static function meterLock(string $pid, string $app): string
    {
        return 'ec-meter-'.substr(hash('sha256', $pid."\0".$app), 0, 55);
    }

    public function metered(array $app, callable $work): mixed
    {
        return $this->locked(self::meterLock($app['pid'], $app['slug']), $work);
    }

    private function locked(string $name, callable $work): mixed
    {
        $got = $this->db->query("SELECT GET_LOCK('$name', 0)")->fetchColumn();
        if ((string)$got === '0') {
            if ($this->root) Operations::count($this->root,'lock_waits');
            $got = $this->db->query("SELECT GET_LOCK('$name', 5)")->fetchColumn();
            if ((int)$got !== 1 && $this->root) Operations::count($this->root,'lock_timeouts');
        }
        Fault::check((int)$got === 1, 'busy', 503);
        try {
            $this->db->beginTransaction();
            try {
                $out = $work();
                $this->db->commit();
                return $out;
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                throw $e;
            }
        } finally {
            $this->db->query("DO RELEASE_LOCK('$name')");
        }
    }

    public function has(string $kind, string $name): bool
    {
        if ($kind === 'index') {
            return (bool)$this->one('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND index_name=? LIMIT 1', [$name]);
        }
        return (bool)$this->one('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?', [$name]);
    }

    public function hasColumn(string $table, string $column): bool
    {
        return (bool)$this->one('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?', [$table, $column]);
    }

    public function check(): string
    {
        try {
            $this->db->query('SELECT 1')->fetchColumn();
            return 'ok';
        } catch (\Throwable) {
            return 'failed';
        }
    }

    /** Tests only: empties every table and re-imports control-mysql.sql. Refuses unless EC_ALLOW_RESET=1. */
    public function reset(): void
    {
        if (getenv('EC_ALLOW_RESET') !== '1') throw new \LogicException('reset is for tests only');
        $this->db->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($this->db->query('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $this->db->exec('DROP TABLE IF EXISTS `'.str_replace('`', '', (string)$t).'`');
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS=1');
        self::import($this->db);
    }

    public static function import(PDO $db): void
    {
        foreach (self::statements(file_get_contents(__DIR__.'/control-mysql.sql')) as $sql) $db->exec($sql);
    }

    /** Splits the schema file into statements (it uses no procedures or semicolons inside strings). */
    public static function statements(string $file): array
    {
        $file = preg_replace('/^\s*--.*$/m', '', $file);
        return array_values(array_filter(array_map('trim', explode(';', $file)), fn($s) => $s !== ''));
    }
}
