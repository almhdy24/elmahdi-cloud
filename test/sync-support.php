<?php
declare(strict_types=1);
// Test helpers for the sync relay: Ed25519 signing (GMP, tests only; the API itself only verifies), canonical envelopes and
// signed request headers exactly as the waraqatak_sync package builds them (contract 6.4 and 8.2).
use App\Cloud\{Ed25519,SyncEnvelope};

function ed_key(string $seed32): array
{
    $h=hash('sha512',$seed32,true);
    $a=substr($h,0,32);
    $a[0]=chr(ord($a[0])&248);
    $a[31]=chr((ord($a[31])&127)|64);
    $pub=Ed25519::encode(Ed25519::multiply(Ed25519::number($a)));
    return ['a'=>$a,'prefix'=>substr($h,32),'pub'=>$pub,'id'=>SyncEnvelope::deviceId($pub)];
}

function ed_sign(array $k,string $message): string
{
    $l=gmp_init('1000000000000000000000000000000014def9dea2f79cd65812631a5cf5d3ed',16);
    $r=gmp_mod(Ed25519::number(hash('sha512',$k['prefix'].$message,true)),$l);
    $big=Ed25519::encode(Ed25519::multiply($r));
    $h=gmp_mod(Ed25519::number(hash('sha512',$big.$k['pub'].$message,true)),$l);
    return $big.Ed25519::bytes(gmp_mod(gmp_add($r,gmp_mul($h,Ed25519::number($k['a']))),$l));
}

/** A sealed envelope as the package encodes it. The "cipher" is random bytes: the relay never opens it. */
function sync_envelope(array $k,string $group,string $replica,int $seq,string $type='b',?string $cipher=null,int $epoch=1): string
{
    $cipher??=random_bytes(48);
    $unsigned='{"c":{"$b":"'.SyncEnvelope::b64u($cipher).'"},"d":"'.$k['id'].'","e":'.$epoch.',"g":"'.$group.'","k":"0011223344556677","n":{"$b":"'
        .SyncEnvelope::b64u(random_bytes(24)).'"},"r":"'.$replica.'","s":'.$seq.',"t":"'.$type.'","v":1}';
    return substr($unsigned,0,-1).',"x":{"$b":"'.SyncEnvelope::b64u(ed_sign($k,SyncEnvelope::LABEL.$unsigned)).'"}}';
}

/** X-Sync-* headers (lower-case names) for one request. */
function sync_headers(array $k,string $group,string $path,string $body,int $ts,?string $nonce=null): array
{
    $nonce??=SyncEnvelope::b64u(random_bytes(16));
    $text="WQS1-REQ\nPOST\n".$path."\n".$group."\n".$k['id']."\n".$ts."\n".$nonce."\n".hash('sha256',$body);
    return ['x-sync-group'=>$group,'x-sync-device'=>$k['id'],'x-sync-timestamp'=>(string)$ts,'x-sync-nonce'=>$nonce,
        'x-sync-signature'=>SyncEnvelope::b64u(ed_sign($k,$text))];
}

function sync_id(): string
{
    return bin2hex(random_bytes(16));
}

/** The vectors under test/fixtures/sync, checked against the digests recorded in its README. */
function sync_vector(string $name): array
{
    $file=__DIR__.'/fixtures/sync/'.$name;
    $readme=(string)file_get_contents(__DIR__.'/fixtures/sync/README.md');
    if (!preg_match('/`'.preg_quote($name,'/').'` \| `([0-9a-f]{64})`/',$readme,$m) || !hash_equals($m[1],hash_file('sha256',$file))) {
        throw new RuntimeException('vector file changed: '.$name);
    }
    $contract=getenv('WARAQATAK_SYNC') ?: (getenv('HOME').'/projects/waraqatak-sync');
    if (is_dir($contract.'/.git')) {
        $ref=getenv('WARAQATAK_SYNC_REF') ?: 'v1.0.0-rc.2';
        $tagged=shell_exec('git -C '.escapeshellarg($contract).' show '.escapeshellarg($ref.':conformance/'.$name).' 2>/dev/null');
        if (is_string($tagged) && $tagged!=='' && !hash_equals(hash('sha256',$tagged),hash_file('sha256',$file))) throw new RuntimeException('vector differs from the contract tag: '.$name);
    }
    return json_decode((string)file_get_contents($file),true,64,JSON_THROW_ON_ERROR);
}
