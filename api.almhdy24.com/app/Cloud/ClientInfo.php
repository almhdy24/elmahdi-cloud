<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Owner-only diagnostic: how the server sees the caller. It exists to answer one question on the real host: is every visitor
 * counted as the same address (a reverse proxy that PHP does not see through) or as themselves? Rate limits key on the address
 * reported here. Header VALUES are never returned, only whether a header is present; the address returned is the caller's own.
 */
final class ClientInfo
{
    /** Headers a proxy normally adds. Names only are reported. */
    public const PROXY_HEADERS=['X-Forwarded-For','X-Forwarded-Proto','X-Forwarded-Host','X-Real-IP','Forwarded','Via','Client-IP','True-Client-IP','CF-Connecting-IP','X-Client-IP'];

    /**
     * @param array<string,mixed> $server the $_SERVER array
     * @param string $detected the address the framework uses for rate limits
     * @param array<string,string> $trusted Config\App::$proxyIPs (proxy address or range => header)
     */
    public static function describe(array $server,string $detected,array $trusted,string $group,int $limit,?array $bucket): array
    {
        $remote=is_string($server['REMOTE_ADDR'] ?? null) ? $server['REMOTE_ADDR'] : '';
        $present=[];
        foreach (self::PROXY_HEADERS as $name) {
            if (isset($server['HTTP_'.strtoupper(str_replace('-','_',$name))])) $present[]=$name;
        }
        $public=$remote!=='' && filter_var($remote,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)!==false;
        $trustsProxy=$trusted!==[];
        if ($present && !$public && !$trustsProxy) {
            $verdict='shared_address_likely';
            $advice='PHP sees a private or local address while proxy headers are present: every visitor probably shares one rate-limit bucket. Make the web server restore the real client address (Plesk: Apache mod_remoteip or nginx real_ip) so REMOTE_ADDR is the visitor; only as a last resort list the proxy address in Config\App::$proxyIPs.';
        } elseif ($present && $public) {
            $verdict='proxy_headers_present';
            $advice='REMOTE_ADDR is a public address and proxy headers are present. If your own address from another network shows a different value here, the real address is restored correctly. If this value is the same from every network, the host is a proxy.';
        } elseif ($public) {
            $verdict='direct';
            $advice='No proxy headers and a public address: the server sees clients directly. Check once from a second network (mobile data versus Wi-Fi): the address must differ.';
        } else {
            $verdict='local';
            $advice='The address is private or local (a local preview or tests). Nothing to configure here.';
        }
        return ['detected_ip'=>$detected,'remote_addr'=>$remote,'remote_addr_is_public'=>$public,'proxy_headers_present'=>$present,
            'forwarded_for_differs'=>self::differs($server,$remote),'trusted_proxies'=>array_keys($trusted),'trusted_proxy_headers'=>array_values($trusted),
            'rate_limit'=>['group'=>$group,'key'=>$group.'|'.$detected,'limit_per_minute'=>$limit,'used'=>$bucket['used'] ?? null,'resets_in'=>$bucket['resets_in'] ?? null],
            'verdict'=>$verdict,'advice'=>$advice];
    }

    /** True when the first X-Forwarded-For entry is not REMOTE_ADDR (a hint that a proxy rewrote the peer). The value itself is not returned. */
    private static function differs(array $server,string $remote): ?bool
    {
        $xff=$server['HTTP_X_FORWARDED_FOR'] ?? null;
        if (!is_string($xff) || $xff==='') return null;
        return trim(explode(',',$xff)[0])!==$remote;
    }
}
