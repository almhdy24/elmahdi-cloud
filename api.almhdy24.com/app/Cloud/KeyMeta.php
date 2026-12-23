<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Owner-facing details of an API key (D10): a label such as "Testing" or "Official 1.6.2", and when the key was last used.
 * Kept beside `keys` so that table never changes. On MySQL the table comes from migrations/2026-12-23-key-meta.mysql.sql;
 * until it is imported keys simply show no label and no last use, and labels cannot be saved (schema_outdated).
 */
final class KeyMeta
{
    public const LABEL_MAX = 40;
    /** last_used is rewritten at most this often, so a busy key costs one indexed read per request, not a write. */
    public const TOUCH_EVERY = 3600;

    /** Owner actions create the table on SQLite; app requests never change the console schema ($create false). */
    public static function ready(Db $db, bool $create = true): bool
    {
        if ($create && $db instanceof Store) $db->query('CREATE TABLE IF NOT EXISTS key_meta(kid TEXT PRIMARY KEY,label TEXT NOT NULL DEFAULT \'\',last_used INTEGER)');
        return $db->has('table', 'key_meta');
    }

    public static function label(Db $db, string $kid, mixed $label): void
    {
        $text = Fault::text(is_string($label) ? $label : '', self::LABEL_MAX, true);
        Fault::check(self::ready($db), 'schema_outdated', 409);
        $db->query('INSERT INTO key_meta(kid,label,last_used) VALUES(?,?,NULL) ON CONFLICT(kid) DO UPDATE SET label=excluded.label', [$kid, $text]);
    }

    /** Records a use of the key. Never fails the request it belongs to. */
    public static function touch(Db $db, string $kid): void
    {
        try {
            if (!self::ready($db, false)) return;
            $now = time();
            $row = $db->one('SELECT last_used FROM key_meta WHERE kid=?', [$kid]);
            if ($row && $row['last_used'] !== null && (int)$row['last_used'] > $now - self::TOUCH_EVERY) return;
            $db->query('INSERT INTO key_meta(kid,label,last_used) VALUES(?,\'\',?) ON CONFLICT(kid) DO UPDATE SET last_used=excluded.last_used', [$kid, $now]);
        } catch (\Throwable) {
        }
    }

    /** @return array<string,array{label:string,last_used:?int}> by key id */
    public static function all(Db $db, string $pid): array
    {
        if (!self::ready($db)) return [];
        $out = [];
        foreach ($db->rows('SELECT m.kid,m.label,m.last_used FROM key_meta m JOIN keys k ON k.id=m.kid WHERE k.pid=?', [$pid]) as $r) {
            $out[$r['kid']] = ['label' => (string)$r['label'], 'last_used' => $r['last_used'] === null ? null : (int)$r['last_used']];
        }
        return $out;
    }
}
