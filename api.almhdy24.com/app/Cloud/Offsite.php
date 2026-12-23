<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Encrypted off-host backups (review feature 3). Every file is encrypted before it leaves the host, with a 32-byte key that
 * exists only in the private .env (backup.key, base64). Format "ECB1": header (magic, chunk size, random 12-byte base nonce),
 * then chunks of [4-byte length][ciphertext][16-byte tag], AES-256-GCM, nonce = base nonce with the chunk index in its last
 * 8 bytes, and the header, index and a last-chunk flag as additional data: reordered, swapped, truncated or altered files
 * fail to decrypt. Streams in chunks, so memory stays small whatever the file size.
 */
final class Offsite
{
    public const MAGIC = 'ECB1';
    public const CHUNK = 1048576;
    public const KEEP_DAYS = 14;

    public static function key(?string $configured): string
    {
        $key = is_string($configured) ? base64_decode(trim($configured), true) : false;
        Fault::check(is_string($key) && strlen($key) === 32, 'backup_key_missing', 503);
        return $key;
    }

    public static function encryptFile(string $in, string $out, string $key): void
    {
        $src = fopen($in, 'rb');
        $dst = fopen($out, 'xb');
        Fault::check($src && $dst, 'backup_failed', 503);
        try {
            $nonce = random_bytes(12);
            $header = self::MAGIC.pack('N', self::CHUNK).$nonce;
            fwrite($dst, $header);
            $index = 0;
            $chunk = fread($src, self::CHUNK);
            do {
                $next = feof($src) ? '' : fread($src, self::CHUNK);
                $last = $next === '' || $next === false;
                $tag = '';
                $cipher = openssl_encrypt((string)$chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, self::nonce($nonce, $index), $tag, self::aad($header, $index, $last), 16);
                Fault::check(is_string($cipher), 'backup_failed', 503);
                fwrite($dst, pack('N', strlen($cipher)).$cipher.$tag);
                $index++;
                $chunk = $next;
            } while (!$last);
        } finally {
            fclose($src);
            fclose($dst);
        }
    }

    public static function decryptFile(string $in, string $out, string $key): void
    {
        $src = fopen($in, 'rb');
        $dst = fopen($out, 'xb');
        Fault::check($src && $dst, 'backup_failed', 503);
        try {
            $header = fread($src, 20);
            Fault::check(is_string($header) && strlen($header) === 20 && str_starts_with($header, self::MAGIC), 'backup_corrupt', 422);
            $size = unpack('N', substr($header, 4, 4))[1];
            $nonce = substr($header, 8, 12);
            $index = 0;
            $done = false;
            while (!$done) {
                $len = fread($src, 4);
                Fault::check(is_string($len) && strlen($len) === 4, 'backup_corrupt', 422);
                $n = unpack('N', $len)[1];
                Fault::check($n <= $size, 'backup_corrupt', 422);
                $cipher = $n > 0 ? fread($src, $n) : '';
                $tag = fread($src, 16);
                Fault::check(strlen((string)$cipher) === $n && is_string($tag) && strlen($tag) === 16, 'backup_corrupt', 422);
                // The last chunk is the one that decrypts with the last flag; a file cut before it never ends.
                $plain = openssl_decrypt((string)$cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, self::nonce($nonce, $index), $tag, self::aad($header, $index, true));
                if (is_string($plain)) {
                    $done = true;
                    Fault::check(fread($src, 1) === '' && feof($src), 'backup_corrupt', 422);
                } else {
                    $plain = openssl_decrypt((string)$cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, self::nonce($nonce, $index), $tag, self::aad($header, $index, false));
                    Fault::check(is_string($plain), 'backup_corrupt', 422);
                }
                fwrite($dst, $plain);
                $index++;
            }
        } catch (\Throwable $e) {
            fclose($dst);
            $dst = null;
            @unlink($out);
            throw $e instanceof Fault ? $e : new Fault('backup_corrupt', 422);
        } finally {
            fclose($src);
            if ($dst) fclose($dst);
        }
    }

    private static function nonce(string $base, int $index): string
    {
        return substr($base, 0, 4).(substr($base, 4) ^ pack('J', $index));
    }

    private static function aad(string $header, int $index, bool $last): string
    {
        return $header.pack('J', $index).($last ? "\1" : "\0");
    }

    /**
     * One backup run: `$files` maps object names to local plaintext files (snapshots made by the caller). Each is encrypted to
     * a temp file, uploaded under offsite/<day>/, and a manifest (names, sizes, SHA-256 of the plaintext) goes last. Then days
     * older than KEEP_DAYS are removed. `$put(key, file)`, `$list(prefix): list<key>` and `$delete(key)` are the transport.
     * @return array{day:string,files:int,bytes:int,removed:int}
     */
    public static function run(array $files, string $key, string $tmp, callable $put, callable $list, callable $delete, ?int $now = null): array
    {
        $now ??= time();
        $day = gmdate('Y-m-d', $now);
        $manifest = ['day' => $day, 'created' => $now, 'files' => []];
        $bytes = 0;
        foreach ($files as $name => $path) {
            Fault::check(preg_match('/^[A-Za-z0-9_.-]{1,120}$/D', $name) === 1 && is_file($path), 'backup_failed', 503);
            $enc = $tmp.'/'.bin2hex(random_bytes(8)).'.enc';
            try {
                self::encryptFile($path, $enc, $key);
                $put("offsite/$day/$name.enc", $enc);
                $bytes += filesize($enc);
            } finally {
                if (is_file($enc)) unlink($enc);
            }
            $manifest['files'][] = ['name' => $name, 'bytes' => filesize($path), 'sha256' => hash_file('sha256', $path)];
        }
        $plain = $tmp.'/'.bin2hex(random_bytes(8)).'.json';
        $enc = $plain.'.enc';
        try {
            file_put_contents($plain, json_encode($manifest, JSON_PRETTY_PRINT));
            self::encryptFile($plain, $enc, $key);
            $put("offsite/$day/manifest.json.enc", $enc);
        } finally {
            foreach ([$plain, $enc] as $f) if (is_file($f)) unlink($f);
        }
        $cut = gmdate('Y-m-d', $now - self::KEEP_DAYS * 86400);
        $removed = 0;
        foreach ($list('offsite/') as $object) {
            if (preg_match('~^offsite/(\d{4}-\d{2}-\d{2})/~', $object, $m) === 1 && $m[1] < $cut) { $delete($object); $removed++; }
        }
        return ['day' => $day, 'files' => count($files), 'bytes' => $bytes, 'removed' => $removed];
    }
}
