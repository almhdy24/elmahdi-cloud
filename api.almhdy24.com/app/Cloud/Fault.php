<?php

declare(strict_types=1);
namespace App\Cloud;

final class Fault extends \RuntimeException
{
    /** @param array<string,mixed> $details Safe, client-visible context such as the current revision. */
    public function __construct(string $code, int $status = 422, public readonly array $details = [])
    {
        parent::__construct($code, $status);
    }

    public static function check(mixed $ok, string $code = 'invalid_input', int $status = 422): void
    {
        if (!$ok) {
            throw new self($code, $status);
        }
    }

    public static function text(mixed $v, int $max, bool $optional = false): string
    {
        self::check(is_string($v) && mb_check_encoding($v, 'UTF-8') && mb_strlen($v) <= $max && ($optional || trim($v) !== '') && !str_contains($v, "\0"));
        return trim($v);
    }

    public static function slug(mixed $v): string
    {
        self::check(is_string($v) && preg_match('/^[a-z][a-z0-9-]{1,39}$/D', $v), 'invalid_id');
        return $v;
    }
}
