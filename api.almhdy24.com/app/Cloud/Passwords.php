<?php

declare(strict_types=1);
namespace App\Cloud;

/** One place for password hashing: Argon2id when this PHP has it, otherwise bcrypt at cost 12. */
final class Passwords
{
    private static function algo(): array
    {
        return defined('PASSWORD_ARGON2ID') ? [PASSWORD_ARGON2ID,['memory_cost'=>19456,'time_cost'=>2,'threads'=>1]]
            : [PASSWORD_BCRYPT,['cost'=>12]];
    }

    public static function hash(string $password): string
    {
        [$algo,$options]=self::algo();
        return password_hash($password,$algo,$options);
    }

    public static function needsRehash(string $hash): bool
    {
        [$algo,$options]=self::algo();
        return password_needs_rehash($hash,$algo,$options);
    }

    /** Spend the same time as a real check so an unknown account looks like a wrong password. */
    public static function decoy(string $password): void
    {
        static $hash=null;
        $hash??=self::hash('decoy');
        password_verify($password,$hash);
    }
}
