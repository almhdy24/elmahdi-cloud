<?php

declare(strict_types=1);
namespace App\Cloud;

final class Fault extends \RuntimeException
{
    public static function check(mixed $ok, string $code = 'invalid_input', int $status = 422): void
    {
        if (!$ok) {
            throw new self($code, $status);
        }
    }

    public static function text(mixed $v, int $max, bool $optional = false): string
    {
        self::check(is_string($v) && mb_strlen($v) <= $max && ($optional || trim($v) !== '') && !str_contains($v, "\0"));
        return trim($v);
    }

    public static function slug(mixed $v): string
    {
        self::check(is_string($v) && preg_match('/^[a-z][a-z0-9-]{1,39}$/D', $v), 'invalid_id');
        return $v;
    }
}
