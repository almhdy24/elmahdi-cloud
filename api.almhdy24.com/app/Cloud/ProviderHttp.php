<?php

declare(strict_types=1);
namespace App\Cloud;

/** Fixed HTTPS origins, bounded synchronous transfers. Tests substitute a local adapter. */
class ProviderHttp
{
    public function send(string $url,string $method,string $body,array $headers=[],?string $aws=null): string
    {
        Fault::check(extension_loaded('curl'),'curl_unavailable',503);
        $host=parse_url($url,PHP_URL_HOST);
        Fault::check(str_starts_with($url,'https://') &&
            (in_array($host,['api.openai.com','generativelanguage.googleapis.com','api.resend.com'],true)
             || preg_match('/^[a-f0-9]{32}\.r2\.cloudflarestorage\.com$/D',$host)),'invalid_provider',503);
        $c=curl_init($url);
        $out='';
        $max=$aws===null?262144:1048576;
        $options=[
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_TIMEOUT=>$host==='api.resend.com'?6:($aws===null?25:15),   // a long AI completion needs more than R2 doesCURLOPT_CONNECTTIMEOUT=>4,CURLOPT_CUSTOMREQUEST=>$method,
            CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_WRITEFUNCTION=>static function ($c,$data) use (&$out,$max) {
                if (strlen($out)+strlen($data)>$max) return 0;
                $out.=$data;
                return strlen($data);
            }
        ];
        if ($method==='PUT'||$method==='POST') $options[CURLOPT_POSTFIELDS]=$body;
        if ($aws!==null) {
            Fault::check(defined('CURLOPT_AWS_SIGV4'),'sigv4_unavailable',503);
            $options[CURLOPT_AWS_SIGV4]='aws:amz:auto:s3';
            $options[CURLOPT_USERPWD]=$aws;
        }
        Fault::check(curl_setopt_array($c,$options),'provider_unavailable',502);
        $ok=curl_exec($c);
        $status=curl_getinfo($c,CURLINFO_RESPONSE_CODE);
        if ($host==='api.resend.com' && ($status===408 || $status>=500)) throw new Fault('provider_transient',502);
        if (!$ok || $status<200 || $status>=300) throw new Fault('provider_unavailable',502,$ok?['provider_status'=>$status]:[]);
        return $out;
    }

    public function json(string $url,string $key,array $body,array $extra=[]): array
    {
        $raw=$this->send($url,'POST',json_encode($body,JSON_THROW_ON_ERROR),[
            'Authorization: Bearer '.$key,'Content-Type: application/json',...$extra]);
        $result=json_decode($raw,true,32);
        Fault::check(is_array($result),'provider_response',502);
        return $result;
    }
}
