<?php

declare(strict_types=1);
namespace App\Cloud;

/** Cheap host and data checks for the owner. Nothing here reads user data or touches a provider. */
final class Health
{
    private const REQUIRED=['sqlite3','pdo_sqlite','fileinfo','curl','mbstring','openssl'];

    /** For /health/ready: true when the console database answers and the data folder is writable. Cached for 3 seconds. */
    public static function ready(string $root): bool
    {
        $cache=$root.'ready.cache';
        $now=time();
        $hit=@file_get_contents($cache);
        if (is_string($hit) && preg_match('/^(\d+) ([01])$/D',$hit,$m) && $now-(int)$m[1]<3) return $m[2]==='1';
        try {
            $ok=is_file($root.'owner.php') && is_writable($root)
                && Control::open($root)->one('SELECT count(*) n FROM projects')!==null;
        } catch (\Throwable) {
            $ok=false;
        }
        @file_put_contents($cache,$now.' '.($ok?'1':'0'),LOCK_EX);
        return $ok;
    }

    /** @return array{problems:list<string>,php:array<string,mixed>,extensions:array<string,bool>,argon2id:bool,integrity:string} */
    public static function check(Db $control,string $root): array
    {
        $extensions=[];
        foreach (array_merge(self::REQUIRED,Control::configured()?['pdo_mysql']:[]) as $name) $extensions[$name]=extension_loaded($name);
        $display=strtolower((string)ini_get('display_errors'));
        $php=['version'=>PHP_VERSION,'sapi'=>PHP_SAPI,'memory_limit'=>(string)ini_get('memory_limit'),
            'max_execution_time'=>(int)ini_get('max_execution_time'),'display_errors'=>!in_array($display,['','0','off','false','no','stderr'],true)];
        $integrity='ok';
        try {
            $integrity=$control->check();
        } catch (\Throwable) {
            $integrity='failed';
        }
        $problems=[];
        foreach ($extensions as $name=>$loaded) if (!$loaded) $problems[]='extension_missing:'.$name;
        if ($php['display_errors']) $problems[]='display_errors_on';
        if ($integrity!=='ok') $problems[]='integrity_failed';
        if (!is_writable($root)) $problems[]='root_not_writable';
        $free=@disk_free_space($root);
        if (is_float($free) && $free<50*1048576) $problems[]='disk_low';
        return ['operations'=>Operations::report($root),'problems'=>$problems,'php'=>$php,'extensions'=>$extensions,'argon2id'=>defined('PASSWORD_ARGON2ID'),'integrity'=>$integrity];
    }
}
