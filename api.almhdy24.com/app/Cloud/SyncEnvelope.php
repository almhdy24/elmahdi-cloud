<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Sealed sync envelopes (contract 6.4) as the relay sees them: canonical JSON
 * {"c":{"$b":cipher},"d":device,"e":epoch,"g":group,"k":keyId,"n":{"$b":nonce},"r":replica,"s":seq,"t":"b"|"s","v":1,"x":{"$b":signature}}.
 *
 * The relay reads only the clear header and checks the author's Ed25519 signature over
 * "waraqatak-sync/v1/envelope\n" || canonical({c,d,e,g,k,n,r,s,t,v}). It never decrypts and never inspects the cipher.
 *
 * Canonical form is unique, so the parser accepts exactly that byte layout and nothing else (any other spelling would be
 * refused by the apps' decoders, contract 4.2). It works on a stream of chunks, so a 64 MiB snapshot never has to be held
 * in memory: the cipher is only scanned for its alphabet, and the signed message is fed to the verifier chunk by chunk.
 */
final class SyncEnvelope
{
    public const LABEL = "waraqatak-sync/v1/envelope\n";
    public const PROTOCOL = 1;
    private const PREFIX = '{"c":{"$b":"';
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
    /** `,"x":{"$b":"` + 86 characters + `"}}`: the signature field is always the last 101 bytes. */
    private const SIG_FIELD = 101;
    private const TAIL = '/^"\},"d":"([0-9a-f]{32})","e":(0|[1-9][0-9]{0,15}),"g":"([0-9a-f]{32})","k":"([0-9a-f]{16})","n":\{"\$b":"([A-Za-z0-9_-]{32})"\},'
        .'"r":"([0-9a-f]{32})","s":([1-9][0-9]{0,15}),"t":"([bs])","v":([1-9][0-9]{0,15}),"x":\{"\$b":"([A-Za-z0-9_-]{86})"\}\}$/D';
    private const MAX_SAFE = 9007199254740991;

    public static function b64u(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** Strict base64url without padding: only the canonical spelling of some bytes is accepted. */
    public static function unb64u(mixed $text, ?int $length = null): ?string
    {
        if (!is_string($text) || strlen($text) % 4 === 1 || strspn($text, self::ALPHABET) !== strlen($text)) return null;
        $bytes = base64_decode(strtr($text, '-_', '+/').str_repeat('=', (4 - strlen($text) % 4) % 4), true);
        if ($bytes === false || self::b64u($bytes) !== $text) return null;
        if ($length !== null && strlen($bytes) !== $length) return null;
        return $bytes;
    }

    public static function isId(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[0-9a-f]{32}$/D', $v) === 1;
    }

    /** Device id = hex(SHA-256("waraqatak-sync/v1/device-id" || Ed25519 public key))[0:32] (contract 2.1). */
    public static function deviceId(string $signPublic): string
    {
        return substr(hash('sha256', 'waraqatak-sync/v1/device-id'.$signPublic), 0, 32);
    }

    /**
     * @param callable():iterable<string> $source yields the envelope bytes in order; called again to stream the signed message
     * @return array{device:string,epoch:int,group:string,key:string,replica:string,seq:int,type:string,version:int,signature:string,hash:string,size:int,message:\Closure}
     */
    public static function parse(callable $source): array
    {
        $hash = hash_init('sha256');
        $size = 0;
        $head = '';
        $state = 0;            // 0 prefix, 1 cipher characters, 2 the rest
        $tail = '';
        $cipher = 0;
        $last = '';
        foreach ($source() as $chunk) {
            $n = strlen($chunk);
            if ($n === 0) continue;
            hash_update($hash, $chunk);
            $size += $n;
            $pos = 0;
            if ($state === 0) {
                $need = strlen(self::PREFIX) - strlen($head);
                $head .= substr($chunk, 0, $need);
                $pos = min($n, $need);
                if (strlen($head) < strlen(self::PREFIX)) continue;
                if ($head !== self::PREFIX) self::bad();
                $state = 1;
            }
            if ($state === 1 && $pos < $n) {
                $quote = strpos($chunk, '"', $pos);
                $end = $quote === false ? $n : $quote;
                $run = $end - $pos;
                if ($run > 0) {
                    if (strspn($chunk, self::ALPHABET, $pos, $run) !== $run) self::bad();
                    $cipher += $run;
                    $last = $chunk[$end - 1];
                }
                if ($quote === false) continue;
                $state = 2;
                $pos = $quote;
            }
            if ($state === 2 && $pos < $n) {
                $tail .= substr($chunk, $pos);
                if (strlen($tail) > 512) self::bad();
            }
        }
        if ($state !== 2 || preg_match(self::TAIL, $tail, $m) !== 1) self::bad();
        // The cipher's base64url must be canonical too: no impossible length, no stray bits in the last character.
        $rest = $cipher % 4;
        if ($rest === 1) self::bad();
        if ($rest > 1 && (strpos(self::ALPHABET, $last) & ($rest === 2 ? 0x0f : 0x03)) !== 0) self::bad();
        $epoch = (int)$m[2];
        $seq = (int)$m[7];
        $version = (int)$m[9];
        if ((float)$m[2] > self::MAX_SAFE || (float)$m[7] > self::MAX_SAFE || $version !== self::PROTOCOL) self::bad();
        $nonce = self::unb64u($m[5], 24);
        $signature = self::unb64u($m[10], 64);
        if ($nonce === null || $signature === null) self::bad();
        $cut = $size - self::SIG_FIELD;
        $message = static function () use ($source, $cut): \Generator {
            yield self::LABEL;
            $offset = 0;
            foreach ($source() as $chunk) {
                $n = strlen($chunk);
                if ($offset >= $cut) break;
                yield $offset + $n <= $cut ? $chunk : substr($chunk, 0, $cut - $offset);
                $offset += $n;
            }
            yield '}';
        };
        return ['device' => $m[1], 'epoch' => $epoch, 'group' => $m[3], 'key' => $m[4], 'replica' => $m[6], 'seq' => $seq, 'type' => $m[8],
            'version' => $version, 'signature' => $signature, 'hash' => hash_final($hash), 'size' => $size, 'message' => $message];
    }

    /** One envelope held in memory (a batch, at most 1 MiB). */
    public static function parseBytes(string $bytes): array
    {
        return self::parse(static fn() => [$bytes]);
    }

    /** True when the author's key signed this envelope. The key must hash to the envelope's device id (contract 6.4). */
    public static function verify(array $env, string $signPublic): bool
    {
        if (self::deviceId($signPublic) !== $env['device']) return false;
        if ($env['size'] <= 2097152) return Ed25519::verify($env['signature'], implode('', iterator_to_array(($env['message'])(), false)), $signPublic);
        return Ed25519::verifyStream($env['signature'], ($env['message'])(), $signPublic);
    }

    private static function bad(): never
    {
        throw new Fault('bad_envelope', 422);
    }
}
