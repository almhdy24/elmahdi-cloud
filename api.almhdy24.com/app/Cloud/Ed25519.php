<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Ed25519 signature verification (RFC 8032) for the sync relay.
 *
 * Backends: libsodium when the extension is loaded (fast path, whole message in memory), otherwise a GMP implementation
 * of the same checks. A message that is too large to hold in memory (a multi-part snapshot) is verified by streaming:
 * k = SHA-512(R || A || M) is hashed chunk by chunk and the group equation is checked with sodium's core functions or GMP.
 *
 * Rules (as libsodium's crypto_sign_verify_detached): S must be canonical (S < L), R and A must not be of small order,
 * A must be a canonical encoding, and the recomputed R' = [S]B - [k]A must equal R byte for byte (cofactorless).
 */
final class Ed25519
{
    /** Tests only: 'gmp' forces the GMP path, 'sodium' forces sodium. null picks the best available. */
    public static ?string $force = null;

    /** Above this many message bytes the stream path is used instead of sodium's in-memory verify. */
    public const MEMORY_LIMIT = 16777216;

    private static ?array $c = null;

    /** 'sodium', 'gmp' or '' when this PHP cannot verify signatures at all. */
    public static function backend(): string
    {
        if (self::$force !== null) return self::$force;
        if (function_exists('sodium_crypto_sign_verify_detached')) return 'sodium';
        if (extension_loaded('gmp')) return 'gmp';
        return '';
    }

    public static function available(): bool
    {
        return self::backend() !== '';
    }

    public static function verify(string $sig, string $message, string $pub): bool
    {
        if (strlen($sig) !== 64 || strlen($pub) !== 32) return false;
        if (self::backend() === 'sodium' && strlen($message) <= self::MEMORY_LIMIT) {
            try {
                return sodium_crypto_sign_verify_detached($sig, $message, $pub);
            } catch (\Throwable) {
                return false;
            }
        }
        return self::verifyStream($sig, [$message], $pub);
    }

    /** @param iterable<string> $chunks the message, in order */
    public static function verifyStream(string $sig, iterable $chunks, string $pub): bool
    {
        if (strlen($sig) !== 64 || strlen($pub) !== 32) return false;
        $backend = self::backend();
        if ($backend === 'sodium' && !extension_loaded('gmp') && !function_exists('sodium_crypto_core_ed25519_sub')) {
            // Old sodium without the core functions and no GMP: only the in-memory verify is possible.
            $message = '';
            foreach ($chunks as $chunk) {
                $message .= $chunk;
                if (strlen($message) > self::MEMORY_LIMIT) return false;
            }
            try { return sodium_crypto_sign_verify_detached($sig, $message, $pub); } catch (\Throwable) { return false; }
        }
        if ($backend === '') return false;
        $r = substr($sig, 0, 32);
        $s = substr($sig, 32, 32);
        $h = hash_init('sha512');
        hash_update($h, $r.$pub);
        foreach ($chunks as $chunk) hash_update($h, $chunk);
        $digest = hash_final($h, true);
        if ($backend === 'sodium' && function_exists('sodium_crypto_core_ed25519_sub') && !extension_loaded('gmp')) {
            return self::sodiumEquation($r, $s, $pub, $digest);
        }
        return self::gmpEquation($r, $s, $pub, $digest);
    }

    private static function sodiumEquation(string $r, string $s, string $pub, string $digest): bool
    {
        try {
            if (!self::canonicalScalar($s)) return false;
            if (!sodium_crypto_core_ed25519_is_valid_point($pub)) return false;
            $k = sodium_crypto_core_ed25519_scalar_reduce($digest);
            $sb = sodium_crypto_scalarmult_ed25519_base_noclamp($s);
            $ka = sodium_crypto_scalarmult_ed25519_noclamp($k, $pub);
            return hash_equals(sodium_crypto_core_ed25519_sub($sb, $ka), $r);
        } catch (\Throwable) {
            return false;
        }
    }

    // ----- GMP implementation ---------------------------------------------------------------------------------------

    private static function c(): array
    {
        if (self::$c !== null) return self::$c;
        $p = gmp_sub(gmp_pow(2, 255), 19);
        $d = gmp_mod(gmp_mul(-121665, gmp_invert(121666, $p)), $p);
        $l = gmp_add(gmp_pow(2, 252), gmp_init('27742317777372353535851937790883648493'));
        $i = gmp_powm(2, gmp_div_q(gmp_sub($p, 1), 4), $p);
        self::$c = ['p' => $p, 'd' => $d, 'd2' => gmp_mod(gmp_mul($d, 2), $p), 'l' => $l, 'i' => $i];
        $by = gmp_mod(gmp_mul(4, gmp_invert(5, $p)), $p);
        self::$c['b'] = self::decode(self::bytes($by));
        return self::$c;
    }

    /** Little-endian bytes to a number. */
    public static function number(string $bytes): \GMP
    {
        return $bytes === '' ? gmp_init(0) : gmp_import($bytes, 1, GMP_LSW_FIRST);
    }

    /** A number to 32 little-endian bytes. */
    public static function bytes(\GMP $n): string
    {
        return str_pad(gmp_cmp($n, 0) === 0 ? '' : gmp_export($n, 1, GMP_LSW_FIRST), 32, "\0");
    }

    private static function canonicalScalar(string $s): bool
    {
        if (!extension_loaded('gmp')) {
            // S < L, compared as 256-bit little-endian numbers without GMP.
            $l = "\xed\xd3\xf5\x5c\x1a\x63\x12\x58\xd6\x9c\xf7\xa2\xde\xf9\xde\x14\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\x10";
            for ($i = 31; $i >= 0; $i--) {
                if ($s[$i] !== $l[$i]) return ord($s[$i]) < ord($l[$i]);
            }
            return false;
        }
        return gmp_cmp(self::number($s), self::c()['l']) < 0;
    }

    /** @return array{0:\GMP,1:\GMP,2:\GMP,3:\GMP}|null extended coordinates, or null when the bytes are not a canonical point */
    public static function decode(string $bytes): ?array
    {
        if (strlen($bytes) !== 32) return null;
        $c = self::$c ?? self::c();
        $p = $c['p'];
        $sign = (ord($bytes[31]) >> 7) & 1;
        $bytes[31] = chr(ord($bytes[31]) & 0x7f);
        $y = self::number($bytes);
        if (gmp_cmp($y, $p) >= 0) return null;
        $yy = gmp_mod(gmp_mul($y, $y), $p);
        $u = gmp_mod(gmp_sub($yy, 1), $p);
        $v = gmp_mod(gmp_add(gmp_mul($c['d'], $yy), 1), $p);
        $v3 = gmp_mod(gmp_mul(gmp_mul($v, $v), $v), $p);
        $v7 = gmp_mod(gmp_mul(gmp_mul($v3, $v3), $v), $p);
        $x = gmp_mod(gmp_mul(gmp_mul($u, $v3), gmp_powm(gmp_mod(gmp_mul($u, $v7), $p), gmp_div_q(gmp_sub($p, 5), 8), $p)), $p);
        $vxx = gmp_mod(gmp_mul($v, gmp_mul($x, $x)), $p);
        if (gmp_cmp($vxx, $u) !== 0) {
            if (gmp_cmp($vxx, gmp_mod(gmp_neg($u), $p)) !== 0) return null;
            $x = gmp_mod(gmp_mul($x, $c['i']), $p);
        }
        if (gmp_cmp($x, 0) === 0 && $sign === 1) return null;
        if (gmp_intval(gmp_mod($x, 2)) !== $sign) $x = gmp_sub($p, $x);
        return [$x, $y, gmp_init(1), gmp_mod(gmp_mul($x, $y), $p)];
    }

    public static function encode(array $pt): string
    {
        $p = self::c()['p'];
        $zi = gmp_invert($pt[2], $p);
        $x = gmp_mod(gmp_mul($pt[0], $zi), $p);
        $y = gmp_mod(gmp_mul($pt[1], $zi), $p);
        $out = self::bytes($y);
        if (gmp_intval(gmp_mod($x, 2)) === 1) $out[31] = chr(ord($out[31]) | 0x80);
        return $out;
    }

    private static function add(array $a, array $b): array
    {
        $c = self::$c;
        $p = $c['p'];
        $aa = gmp_mul(gmp_sub($a[1], $a[0]), gmp_sub($b[1], $b[0]));
        $bb = gmp_mul(gmp_add($a[1], $a[0]), gmp_add($b[1], $b[0]));
        $cc = gmp_mod(gmp_mul(gmp_mul($a[3], $c['d2']), $b[3]), $p);
        $dd = gmp_mul(gmp_mul($a[2], 2), $b[2]);
        $e = gmp_sub($bb, $aa);
        $f = gmp_sub($dd, $cc);
        $g = gmp_add($dd, $cc);
        $h = gmp_add($bb, $aa);
        return [gmp_mod(gmp_mul($e, $f), $p), gmp_mod(gmp_mul($g, $h), $p), gmp_mod(gmp_mul($f, $g), $p), gmp_mod(gmp_mul($e, $h), $p)];
    }

    private static function double(array $a): array
    {
        $p = self::$c['p'];
        $aa = gmp_mul($a[0], $a[0]);
        $bb = gmp_mul($a[1], $a[1]);
        $cc = gmp_mul(gmp_mul($a[2], $a[2]), 2);
        $h = gmp_add($aa, $bb);
        $xy = gmp_add($a[0], $a[1]);
        $e = gmp_sub($h, gmp_mul($xy, $xy));
        $g = gmp_sub($aa, $bb);
        $f = gmp_add($cc, $g);
        return [gmp_mod(gmp_mul($e, $f), $p), gmp_mod(gmp_mul($g, $h), $p), gmp_mod(gmp_mul($f, $g), $p), gmp_mod(gmp_mul($e, $h), $p)];
    }

    private static function negate(array $a): array
    {
        $p = self::$c['p'];
        return [gmp_mod(gmp_neg($a[0]), $p), $a[1], $a[2], gmp_mod(gmp_neg($a[3]), $p)];
    }

    private static function identity(): array
    {
        return [gmp_init(0), gmp_init(1), gmp_init(1), gmp_init(0)];
    }

    private static function isIdentity(array $a): bool
    {
        $p = self::$c['p'];
        return gmp_cmp(gmp_mod($a[0], $p), 0) === 0 && gmp_cmp(gmp_mod(gmp_sub($a[1], $a[2]), $p), 0) === 0;
    }

    private static function smallOrder(array $a): bool
    {
        return self::isIdentity(self::double(self::double(self::double($a))));
    }

    /** [n]P, plain double-and-add (tests and key derivation only; not constant time, never used on secrets in production). */
    public static function multiply(\GMP $n, ?array $pt = null): array
    {
        $c = self::c();
        $pt ??= $c['b'];
        $q = self::identity();
        for ($i = gmp_scan1($n, 0) < 0 ? -1 : 255; $i >= 0; $i--) {
            $q = self::double($q);
            if (gmp_testbit($n, $i)) $q = self::add($q, $pt);
        }
        return $q;
    }

    private static function gmpEquation(string $r, string $s, string $pub, string $digest): bool
    {
        if (!extension_loaded('gmp')) return false;
        $c = self::c();
        $sn = self::number($s);
        if (gmp_cmp($sn, $c['l']) >= 0) return false;
        $a = self::decode($pub);
        if ($a === null || self::smallOrder($a)) return false;
        $rp = self::decode($r);
        if ($rp === null || self::smallOrder($rp)) return false;
        $k = gmp_mod(self::number($digest), $c['l']);
        // [S]B + [k](-A) in one pass (Shamir's trick). Public values only, so variable time is fine.
        $na = self::negate($a);
        $both = self::add($c['b'], $na);
        $q = self::identity();
        for ($i = 255; $i >= 0; $i--) {
            $q = self::double($q);
            $sb = gmp_testbit($sn, $i);
            $kb = gmp_testbit($k, $i);
            if ($sb && $kb) $q = self::add($q, $both);
            elseif ($sb) $q = self::add($q, $c['b']);
            elseif ($kb) $q = self::add($q, $na);
        }
        return hash_equals(self::encode($q), $r);
    }
}
