<?php

declare(strict_types=1);
namespace App\Cloud;

/** What the console code needs from its database. SQLite (`Store`) and MySQL/MariaDB (`MysqlStore`) both provide it. */
interface Db
{
    public function query(string $sql, array $values = []): \PDOStatement;

    /** @return list<array<string,mixed>> */
    public function rows(string $sql, array $values = []): array;

    /** @return array<string,mixed>|null */
    public function one(string $sql, array $values = []): ?array;

    /** Runs $work in one write transaction. Not re-entrant. */
    public function atomic(callable $work): mixed;

    /** True when a table ($kind 'table') or index ($kind 'index') exists. */
    public function has(string $kind, string $name): bool;

    public function hasColumn(string $table, string $column): bool;

    /** 'ok' or a short failure word. */
    public function check(): string;
}
