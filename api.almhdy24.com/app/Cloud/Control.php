<?php

declare(strict_types=1);
namespace App\Cloud;

/** Chooses the console database: MySQL/MariaDB when `database.default.*` is configured in .env, SQLite otherwise (local preview, tests). */
final class Control
{
    public static function configured(): ?array
    {
        $host = self::env('database.default.hostname');
        if ($host === '') return null;
        return ['hostname' => $host, 'database' => self::env('database.default.database'), 'username' => self::env('database.default.username'),
            'password' => self::env('database.default.password'), 'port' => self::env('database.default.port') ?: 3306, 'socket' => self::env('database.default.socket')];
    }

    private static function env(string $key): string
    {
        $v = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        return is_string($v) ? $v : '';
    }

    /** The existing control database under $root (a trailing-slash directory). */
    public static function open(string $root): Db
    {
        $cfg = self::configured();
        try {
            return $cfg ? new MysqlStore($cfg,true,$root) : new Store($root.'control.sqlite');
        } catch (\Throwable $e) {
            Operations::count($root,'console_failures');
            throw $e;
        }
    }

    /** A new, empty control database. $path is the SQLite file (without extension needed); ignored on MySQL, where every table is dropped and re-imported (needs EC_ALLOW_RESET=1). */
    public static function init(string $path): Db
    {
        $cfg = self::configured();
        if ($cfg) {
            $db = new MysqlStore($cfg, false);
            $db->reset();
            return $db;
        }
        return Store::init($path, 'control');
    }
}
