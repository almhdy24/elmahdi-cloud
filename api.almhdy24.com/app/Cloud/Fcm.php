<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Firebase Cloud Messaging HTTP v1. The Firebase service-account JSON lives in the Connectors vault. An RS256 JWT built with
 * openssl is exchanged for an OAuth access token, which is cached (sealed, per environment) in the control database until
 * shortly before it expires. Hosts are fixed in ProviderHttp: oauth2.googleapis.com and fcm.googleapis.com.
 */
final class Fcm
{
    public const SCOPE='https://www.googleapis.com/auth/firebase.messaging';
    public const TOKEN_URL='https://oauth2.googleapis.com/token';
    private const SKEW=120;     // refresh this many seconds before the token expires

    public function __construct(private Db $db,private Connectors $vault,private ProviderHttp $http) {}

    /**
     * Validates an uploaded service-account file and keeps only what is needed.
     * @return array{0:array{project_id:string,client_email:string},1:string} non-secret settings and the normalized JSON to seal
     */
    public static function parseCredential(string $raw): array
    {
        $j=json_decode($raw,true,8);
        Fault::check(is_array($j) && ($j['type'] ?? '')==='service_account','invalid_secret');
        $project=$j['project_id'] ?? '';
        $email=$j['client_email'] ?? '';
        $key=$j['private_key'] ?? '';
        $kid=$j['private_key_id'] ?? '';
        Fault::check(is_string($project) && preg_match('/^[a-z][a-z0-9-]{3,29}$/D',$project)
            && is_string($email) && preg_match('/^[a-z0-9][a-z0-9._-]{0,127}@[a-z0-9-]{4,30}\.iam\.gserviceaccount\.com$/D',$email)
            && is_string($kid) && preg_match('/^[a-f0-9]{0,64}$/D',$kid)
            && is_string($key) && strlen($key)<=4096 && str_starts_with($key,'-----BEGIN PRIVATE KEY-----'),'invalid_secret');
        $pkey=openssl_pkey_get_private($key);
        Fault::check($pkey!==false,'invalid_secret');
        $info=openssl_pkey_get_details($pkey);
        Fault::check(($info['type'] ?? null)===OPENSSL_KEYTYPE_RSA && ($info['bits'] ?? 0)>=2048,'invalid_secret');
        return [['project_id'=>$project,'client_email'=>$email],
            json_encode(['project_id'=>$project,'client_email'=>$email,'private_key_id'=>$kid,'private_key'=>$key],JSON_THROW_ON_ERROR)];
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s),'+/','-_'),'=');
    }

    /** The signed assertion for the OAuth token endpoint. */
    public static function assertion(array $cred,int $now): string
    {
        $head=self::b64(json_encode(['alg'=>'RS256','typ'=>'JWT']+($cred['private_key_id']!=='' ? ['kid'=>$cred['private_key_id']] : [])));
        $claims=self::b64(json_encode(['iss'=>$cred['client_email'],'scope'=>self::SCOPE,'aud'=>self::TOKEN_URL,'iat'=>$now,'exp'=>$now+3600]));
        $pkey=openssl_pkey_get_private($cred['private_key']);
        Fault::check($pkey!==false && openssl_sign($head.'.'.$claims,$signature,$pkey,OPENSSL_ALGO_SHA256),'invalid_secret');
        return $head.'.'.$claims.'.'.self::b64($signature);
    }

    /** The decrypted service account (project_id, client_email, private_key_id, private_key) and its non-secret settings. */
    public function credential(string $pid): array
    {
        $c=$this->vault->read($pid,'fcm');
        $cred=json_decode($c['secret'],true);
        Fault::check(is_array($cred) && isset($cred['project_id'],$cred['client_email'],$cred['private_key']),'vault_unavailable',503);
        $cred['private_key_id']=(string)($cred['private_key_id'] ?? '');
        return $cred;
    }

    /** A valid access token, from the cache when it has more than SKEW seconds left. */
    public function accessToken(string $pid,array $cred,bool $force=false): string
    {
        $now=time();
        $digest=hash('sha256',$cred['client_email']."\0".$cred['private_key_id']."\0".$cred['private_key']);
        if (!$force) {
            $row=$this->db->one('SELECT credential,token,expires FROM push_tokens_cache WHERE pid=?',[$pid]);
            if ($row && hash_equals($row['credential'],$digest) && $row['expires']>$now+self::SKEW) {
                return $this->vault->open($row['token'],'push-token/'.$pid);
            }
        }
        $res=$this->http->exchange(self::TOKEN_URL,'POST',http_build_query(['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>self::assertion($cred,$now)]),
            ['Content-Type: application/x-www-form-urlencoded'],10);
        $j=json_decode($res['body'],true,16);
        if ($res['status']!==200 || !is_array($j) || !is_string($j['access_token'] ?? null) || !is_int($j['expires_in'] ?? null)) {
            // invalid_grant: wrong or revoked key, or a clock that is off by more than a few minutes.
            throw new Fault($res['status']===0 || $res['status']>=500 ? 'provider_unavailable' : 'fcm_auth',502);
        }
        $this->db->query('INSERT INTO push_tokens_cache(pid,credential,token,expires) VALUES(?,?,?,?) ON CONFLICT(pid) DO UPDATE SET credential=excluded.credential,token=excluded.token,expires=excluded.expires',
            [$pid,$digest,$this->vault->seal($j['access_token'],'push-token/'.$pid),$now+max(0,min(3600,$j['expires_in']))]);
        return $j['access_token'];
    }

    public function dropToken(string $pid): void
    {
        $this->db->query('DELETE FROM push_tokens_cache WHERE pid=?',[$pid]);
    }

    public static function url(array $cred): string
    {
        return 'https://fcm.googleapis.com/v1/projects/'.$cred['project_id'].'/messages:send';
    }

    /** One FCM message body for one registration token. $message holds title, body, data, link, ttl, priority. */
    public static function payload(string $token,array $message): string
    {
        $high=$message['priority']==='high';
        $ttl=(int)$message['ttl'];
        $body=['message'=>[
            'token'=>$token,
            'notification'=>['title'=>$message['title'],'body'=>$message['body']],
            'android'=>['priority'=>$high?'HIGH':'NORMAL','ttl'=>$ttl.'s'],
            'apns'=>['headers'=>['apns-priority'=>$high?'10':'5','apns-expiration'=>(string)(time()+$ttl)],'payload'=>['aps'=>['sound'=>'default']]],
            'webpush'=>['headers'=>['TTL'=>(string)$ttl,'Urgency'=>$high?'high':'normal']],
        ]];
        $data=$message['data'];
        if ($message['link']!=='') {
            $data['link']=$message['link'];
            if (str_starts_with($message['link'],'https://')) $body['message']['webpush']['fcm_options']=['link'=>$message['link']];
        }
        if ($data) $body['message']['data']=$data;
        // Unescaped UTF-8: Arabic text costs 2 bytes a letter on the wire, not 6 as \uXXXX.
        return json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }

    /**
     * What an FCM answer means.
     * @return 'ok'|'invalid_token'|'retry'|'auth'|'denied'|'payload'|'failed'
     */
    public static function classify(int $status,string $body): string
    {
        if ($status>=200 && $status<300) return 'ok';
        if ($status===0 || $status===429 || $status===500 || $status===502 || $status===503 || $status===504) return 'retry';
        $j=json_decode($body,true,16);
        $error=is_array($j) && is_array($j['error'] ?? null) ? $j['error'] : [];
        $codes=[(string)($error['status'] ?? '')];
        foreach ($error['details'] ?? [] as $d) if (is_array($d) && isset($d['errorCode']) && is_string($d['errorCode'])) $codes[]=$d['errorCode'];
        if ($status===401) return 'auth';
        if (in_array('UNREGISTERED',$codes,true) || $status===404) return 'invalid_token';
        if (in_array('SENDER_ID_MISMATCH',$codes,true)) return 'invalid_token';
        if ($status===400) {
            // INVALID_ARGUMENT is either a bad token or a bad payload. Only a complaint about the token removes it.
            $text=strtolower((string)($error['message'] ?? ''));
            foreach ($error['details'] ?? [] as $d) {
                foreach (is_array($d) ? ($d['fieldViolations'] ?? []) : [] as $v) if (is_array($v) && ($v['field'] ?? '')==='message.token') return 'invalid_token';
            }
            return str_contains($text,'registration token') || str_contains($text,'not a valid fcm') ? 'invalid_token' : 'payload';
        }
        if ($status===403) return 'denied';
        return 'failed';
    }
}
