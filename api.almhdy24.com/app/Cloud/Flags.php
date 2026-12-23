<?php

declare(strict_types=1);
namespace App\Cloud;

final class Flags
{
    public static function compile(mixed $list): string
    {
        Fault::check(is_array($list) && array_is_list($list) && count($list)<=100, 'invalid_flags');
        $seen = [];
        foreach ($list as $item) {
            $key = $item['key'] ?? '';
            Fault::check(is_string($key) && preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$key)
                && !isset($seen[$key]) && !preg_match('/password|secret|private_key|api_key|access_token/', $key), 'invalid_key');
            $seen[$key] = true;
            $type = $item['type'] ?? '';
            $rules = $item['rules'] ?? [];
            Fault::check(!array_diff(array_keys($item),['key','type','default','rules'])
                && is_array($rules) && array_is_list($rules) && count($rules)<=10 && array_key_exists('default',$item));
            self::typed($type, $item['default']);
            foreach ($rules as $rule) {
                Fault::check(is_array($rule) && array_key_exists('value',$rule)
                    && !array_diff(array_keys($rule),['value','platform','app','min','max','percent']), 'invalid_rule');
                self::typed($type, $rule['value']);
                if (isset($rule['app'])) Fault::slug($rule['app']);
                self::platform($rule['platform'] ?? '');
                foreach (['min','max'] as $v) self::version($rule[$v] ?? '');
                $n = $rule['percent'] ?? 100;
                Fault::check(is_int($n) && $n>=0 && $n<=100, 'invalid_rule');
            }
        }
        $body = json_encode($list, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        Fault::check(strlen($body)<=32768, 'too_large');
        return $body;
    }

    private static function typed(mixed $type, mixed $v): void
    {
        Fault::check(match ($type) {
            'boolean'=>is_bool($v), 'string'=>is_string($v), 'number'=>is_int($v)||(is_float($v) && is_finite($v)),
            'json'=>is_array($v)||is_object($v), default=>false
        }, 'invalid_type');
    }

    private static function platform(mixed $v): void
    {
        Fault::check(in_array($v, ['','android','ios','web','windows','linux','macos','server','other'],true),'invalid_platform');
    }

    private static function version(mixed $v): void
    {
        Fault::check(is_string($v) && (!$v || preg_match('/^\d{1,6}(\.\d{1,6}){0,3}$/D',$v)), 'invalid_version');
    }

    /**
     * C13: Flutter reports `1.6.2+38` (version plus build number). The build part is dropped so rules, the update gate and crash
     * folding see `1.6.2`. Anything that is not a dotted number with an optional `+build` is returned unchanged for the usual check.
     */
    public static function coreVersion(mixed $v): mixed
    {
        return is_string($v) && preg_match('/^(\d{1,6}(?:\.\d{1,6}){0,3})\+[A-Za-z0-9.-]{1,32}$/D',$v,$m) ? $m[1] : $v;
    }

    /** Compares dotted versions as four numbers, so "2.0" equals "2.0.0" (PHP's version_compare says "2.0" < "2.0.0"). */
    public static function older(string $version,string $than): bool
    {
        $pad=static fn(string $v)=>array_pad(array_map('intval',explode('.',$v)),4,0);
        return $pad($version)<$pad($than);
    }

    /**
     * Forced update and maintenance, read from three reserved config keys so no new storage is needed:
     * `min_version` (dotted number), `maintenance` (bool) and `maintenance_message` (text). The server does the
     * comparison, so every app gets the same answer. A client that sends no version is never forced to update.
     */
    public static function gate(object $values, string $version): array
    {
        $version=(string)self::coreVersion($version);
        $v=(array)$values;
        $min=is_string($v['min_version'] ?? null) && preg_match('/^\d{1,6}(\.\d{1,6}){0,3}$/D',$v['min_version']) ? $v['min_version'] : '';
        return [
            'maintenance'=>($v['maintenance'] ?? false)===true,
            'maintenance_message'=>is_string($v['maintenance_message'] ?? null) ? mb_substr($v['maintenance_message'],0,300) : '',
            'update_required'=>$min!=='' && $version!=='' && self::older($version,$min),
            'min_version'=>$min,
        ];
    }

    public static function resolve(string $id, string $body, array $context): object
    {
        $platform = $context['platform'] ?? '';
        $version = self::coreVersion($context['version'] ?? '');
        $install = Fault::text($context['installation'] ?? '',96,true);
        self::platform($platform);
        self::version($version);
        $out = [];
        foreach (json_decode($body,false,32,JSON_THROW_ON_ERROR) as $flag) {
            $out[$flag->key] = $flag->default;
            foreach ($flag->rules ?? [] as $r) {
                if (isset($r->app) && $r->app!==($context['app']??'')) continue;
                if (!empty($r->platform) && $platform!==$r->platform) continue;
                if (!empty($r->min) && (!$version || self::older($version,$r->min))) continue;
                if (!empty($r->max) && (!$version || self::older($r->max,$version))) continue;
                if (($r->percent ?? 100)<100 && (!$install || hexdec(substr(hash('sha256',"$id/$flag->key/$install"),0,6))%100 >= $r->percent)) continue;
                $out[$flag->key] = $r->value;
                break;
            }
        }
        return (object)$out;
    }
}
