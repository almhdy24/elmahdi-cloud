<?php

declare(strict_types=1);
namespace App\Cloud;

/** Only the API holds the root secret. Bind each ciphertext to the environment and adapter. */
final class Connectors
{
    public const AI=['openai','gemini'];
    public const SERVICES=['resend','resend-webhook','r2','fcm'];
    private string $key;

    public function __construct(private Db $db,string $root)
    {
        Fault::check(strlen($root)>=32,'missing_secret',503);
        $this->key=hash_hkdf('sha256',$root,32,'elmahdi-provider-credentials-v1');
    }

    public function save(string $pid,array $in): void
    {
        $service=$in['service']??'';
        Fault::check(in_array($service,[...self::AI,...self::SERVICES],true) && is_bool($in['enabled']??null));
        $old=$this->db->one('SELECT * FROM connectors WHERE pid=? AND service=?',[$pid,$service]);
        $settings=[];
        if ($service==='r2') {
            $account=Fault::text($in['account']??'',32);
            $bucket=Fault::text($in['bucket']??'',63);
            Fault::check(preg_match('/^[a-f0-9]{32}$/D',$account) && preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/D',$bucket),'invalid_bucket');
            $settings=compact('account','bucket');
            if ($old && json_decode($old['settings'],true)!==$settings) {
                Fault::check(!$this->db->one('SELECT id FROM remote_files WHERE pid=? LIMIT 1',[$pid]),'bucket_in_use',409);
            }
        } elseif ($service==='resend') {
            $from=Fault::text($in['from']??'',254);
            Fault::check(filter_var($from,FILTER_VALIDATE_EMAIL),'invalid_email');
            $settings=compact('from');
        }
        if ($service==='fcm') {
            // The whole service-account JSON is the secret (about 2.4 KB). Only its non-secret identity is kept readable.
            $raw=$in['secret'] ?? '';
            Fault::check(is_string($raw) && strlen($raw)<=16384,'invalid_secret');
            if (trim($raw)==='') {
                Fault::check($old,'secret_required');
                $settings=json_decode($old['settings'],true);
                $sealed=$old['ciphertext'];
            } else {
                [$settings,$normalized]=Fcm::parseCredential($raw);
                $sealed=$this->seal($normalized,$pid.'/'.$service);
            }
        } else {
            $secret=Fault::text($in['secret']??'',512,true);
            if ($secret==='') {
                Fault::check($old && json_decode($old['settings'],true)===$settings,'secret_required');
                $sealed=$old['ciphertext'];
            } else {
                Fault::check(preg_match('/^[!-~]{12,512}$/D',$secret),'invalid_secret');
                if ($service==='resend-webhook') {
                    Fault::check(str_starts_with($secret,'whsec_') && strlen((string)base64_decode(substr($secret,6),true))>=16,'invalid_secret');
                }
                if ($service==='r2') {
                    $access=Fault::text($in['access']??'',128);
                    Fault::check(preg_match('/^[a-zA-Z0-9_-]{8,128}$/D',$access));
                    $secret=$access.':'.$secret;
                }
                $sealed=$this->seal($secret,$pid.'/'.$service);
            }
        }
        $this->db->query('INSERT INTO connectors VALUES(?,?,?,?,?,?) ON CONFLICT(pid,service) DO UPDATE SET
            settings=excluded.settings,ciphertext=excluded.ciphertext,enabled=excluded.enabled,updated=excluded.updated',
            [$pid,$service,json_encode($settings),$sealed,(int)$in['enabled'],time()]);
    }

    /** AES-256-GCM with the environment and adapter as associated data. Returns base64 of iv, tag, ciphertext. */
    public function seal(string $plain,string $context): string
    {
        $iv=random_bytes(12);
        $data=openssl_encrypt($plain,'aes-256-gcm',$this->key,OPENSSL_RAW_DATA,$iv,$tag,$context);
        Fault::check($data!==false,'vault_unavailable',503);
        return base64_encode($iv.$tag.$data);
    }

    public function open(string $sealed,string $context): string
    {
        $raw=base64_decode($sealed,true);
        $plain=is_string($raw) && strlen($raw)>28 ? openssl_decrypt(substr($raw,28),'aes-256-gcm',$this->key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),$context) : false;
        Fault::check(is_string($plain),'vault_unavailable',503);
        return $plain;
    }

    public function read(string $pid,string $service): array
    {
        $row=$this->db->one('SELECT settings,ciphertext FROM connectors WHERE pid=? AND service=? AND enabled=1',[$pid,$service]);
        Fault::check($row,'connector_disabled',503);
        $raw=base64_decode($row['ciphertext'],true);
        $secret=openssl_decrypt(substr($raw,28),'aes-256-gcm',$this->key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),$pid.'/'.$service);
        Fault::check(is_string($secret),'vault_unavailable',503);
        return json_decode($row['settings'],true)+['secret'=>$secret];
    }
}
