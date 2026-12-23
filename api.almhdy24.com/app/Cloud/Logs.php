<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Log rotation without a scheduler: CodeIgniter writes one file a day (log-YYYY-MM-DD.log) and nothing removed them.
 * Runs lazily on owner requests, at most once a day (a marker file in the folder), keeps KEEP_DAYS days, deletes only
 * regular files with exactly that name and never follows a symbolic link.
 */
final class Logs
{
    public const KEEP_DAYS = 30;
    private const MARKER = '.pruned';

    /** @return int files removed */
    public static function prune(string $dir, int $keepDays = self::KEEP_DAYS, ?int $now = null): int
    {
        $now ??= time();
        $dir = rtrim($dir, '/').'/';
        if (!is_dir($dir) || is_link(rtrim($dir, '/'))) return 0;
        $today = gmdate('Y-m-d', $now);
        if (@file_get_contents($dir.self::MARKER) === $today) return 0;
        @file_put_contents($dir.self::MARKER, $today, LOCK_EX);
        $cut = gmdate('Y-m-d', $now - $keepDays * 86400);
        $removed = 0;
        foreach (scandir($dir) ?: [] as $name) {
            if (preg_match('/^log-(\d{4}-\d{2}-\d{2})\.log$/D', $name, $m) !== 1 || $m[1] >= $cut) continue;
            $path = $dir.$name;
            if (is_link($path) || !is_file($path)) continue;
            if (@unlink($path)) $removed++;
        }
        return $removed;
    }
}
