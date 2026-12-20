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
        $this->guard($url);
        $c=curl_init($url);
        $out='';
        $max=$aws===null?262144:1048576;
        $options=[
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_TIMEOUT=>$host==='api.resend.com'?6:($aws===null?25:15),   // a long AI completion needs more than R2 does
            CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_CUSTOMREQUEST=>$method,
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

    /** Only these HTTPS hosts may be contacted. Tests and tools substitute the whole class, never this list. */
    protected function guard(string $url): void
    {
        $host=parse_url($url,PHP_URL_HOST);
        Fault::check(is_string($host) && str_starts_with($url,'https://') &&
            (in_array($host,['api.openai.com','generativelanguage.googleapis.com','api.resend.com','oauth2.googleapis.com','fcm.googleapis.com'],true)
             || preg_match('/^[a-f0-9]{32}\.r2\.cloudflarestorage\.com$/D',$host)),'invalid_provider',503);
    }

    /** Protocols curl may use. Narrowed to HTTPS; the transport test widens it for a loopback server. */
    protected function protocols(): int
    {
        return CURLPROTO_HTTPS;
    }

    /** @return array<int,mixed> curl options shared by exchange() and exchangeMany(). */
    private function exchangeOptions(string $method,string $body,array $headers,int $timeout,array &$state): array
    {
        $state=['out'=>'','retry'=>null];
        $options=[
            CURLOPT_PROTOCOLS=>$this->protocols(),CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_TIMEOUT=>max(1,$timeout),CURLOPT_CONNECTTIMEOUT=>min(4,max(1,$timeout)),CURLOPT_CUSTOMREQUEST=>$method,
            CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_WRITEFUNCTION=>static function ($c,$data) use (&$state) {
                if (strlen($state['out'])+strlen($data)>65536) return 0;
                $state['out'].=$data;
                return strlen($data);
            },
            CURLOPT_HEADERFUNCTION=>static function ($c,$line) use (&$state) {
                if (stripos($line,'retry-after:')===0) {
                    $v=trim(substr($line,12));
                    if (ctype_digit($v)) $state['retry']=min(3600,(int)$v);   // HTTP-date forms are ignored: the caller backs off by its own schedule
                }
                return strlen($line);
            },
        ];
        if ($method==='POST'||$method==='PUT') $options[CURLOPT_POSTFIELDS]=$body;
        return $options;
    }

    /**
     * One request whose HTTP status is data, not an error: push must read the body of a 4xx to tell an expired token
     * from a bad request. Transport failures return status 0.
     * @return array{status:int,body:string,retry_after:?int}
     */
    public function exchange(string $url,string $method,string $body,array $headers=[],int $timeout=10): array
    {
        Fault::check(extension_loaded('curl'),'curl_unavailable',503);
        $this->guard($url);
        $state=[];
        $c=curl_init($url);
        Fault::check(curl_setopt_array($c,$this->exchangeOptions($method,$body,$headers,$timeout,$state)),'provider_unavailable',502);
        curl_exec($c);
        $status=(int)curl_getinfo($c,CURLINFO_RESPONSE_CODE);
        return ['status'=>$status,'body'=>$state['out'],'retry_after'=>$state['retry']];
    }

    /**
     * Independent requests at once (curl_multi, at most 20 in flight). Results come back in request order.
     * @param list<array{url:string,method:string,body:string,headers:array}> $requests
     * @return list<array{status:int,body:string,retry_after:?int}>
     */
    public function exchangeMany(array $requests,int $timeout=10): array
    {
        if (count($requests)<2) {
            return array_map(fn($r)=>$this->exchange($r['url'],$r['method'],$r['body'],$r['headers'],$timeout),$requests);
        }
        Fault::check(extension_loaded('curl'),'curl_unavailable',503);
        $multi=curl_multi_init();
        $handles=[];$states=[];$results=[];
        $queue=array_keys($requests);
        $active=0;
        $start=function (int $i) use ($multi,&$handles,&$states,$requests,$timeout,&$active) {
            $r=$requests[$i];
            $this->guard($r['url']);
            $states[$i]=[];
            $c=curl_init($r['url']);
            curl_setopt_array($c,$this->exchangeOptions($r['method'],$r['body'],$r['headers'],$timeout,$states[$i]));
            curl_multi_add_handle($multi,$c);
            $handles[$i]=$c;
            $active++;
        };
        try {
            while ($queue && $active<20) $start(array_shift($queue));
            while ($active>0) {
                curl_multi_exec($multi,$running);
                while ($done=curl_multi_info_read($multi)) {
                    $i=array_search($done['handle'],$handles,true);
                    $results[$i]=['status'=>(int)curl_getinfo($done['handle'],CURLINFO_RESPONSE_CODE),'body'=>$states[$i]['out'],'retry_after'=>$states[$i]['retry']];
                    curl_multi_remove_handle($multi,$done['handle']);
                    unset($handles[$i]);
                    $active--;
                    if ($queue) $start(array_shift($queue));
                }
                if ($active>0) curl_multi_select($multi,0.2);
            }
        } finally {
            foreach ($handles as $c) curl_multi_remove_handle($multi,$c);
            curl_multi_close($multi);
        }
        ksort($results);
        return array_values($results);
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
