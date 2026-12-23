<?php
declare(strict_types=1);
namespace App\Cloud;

/** Private aggregate counters and job receipts, independent of both databases. */
final class Operations
{
    private const ZERO=['console_failures'=>0,'lock_waits'=>0,'lock_timeouts'=>0,'sqlite_busy'=>0];

    private static function read(string $path): array
    {
        $data=json_decode((string)@file_get_contents($path),true);
        return is_array($data)?$data:[];
    }

    public static function count(string $root,string $key): void
    {
        try {
            $path=$root.'operations.json';
            $lock=@fopen($path.'.lock','c');
            if (!$lock || !flock($lock,LOCK_EX)) return;
            $counts=self::read($path)+self::ZERO;
            $counts[$key]++;
            if (@file_put_contents($path.'.tmp',json_encode($counts))!==false) @rename($path.'.tmp',$path);
        } catch (\Throwable) {
            // Never mask the original outage.
        }
    }

    public static function job(string $root,string $name,bool $ok,array $result=[],?int $now=null): void
    {
        $now??=time();
        $path=$root.$name.'.json';
        $last=$ok?$now:(self::read($path)['last_success']??null);
        $data=json_encode(['last_run'=>$now,'last_success'=>$last,'failed'=>!$ok,'result'=>$result],JSON_THROW_ON_ERROR);
        $temp=$path.'.'.bin2hex(random_bytes(6));
        if (file_put_contents($temp,$data)!==strlen($data) || !rename($temp,$path)) {
            @unlink($temp);
            throw new \RuntimeException('job receipt failed');
        }
    }

    public static function report(string $root): array
    {
        $jobs=[];
        foreach (['offsite_backup','sync_purge'] as $name) {
            $job=self::read($root.$name.'.json')+['last_run'=>null,'last_success'=>null,'failed'=>false,'result'=>[]];
            $job['stale']=!$job['last_success'] || time()-$job['last_success']>26*3600;
            $jobs[$name]=$job;
        }
        return ['counters'=>self::read($root.'operations.json')+self::ZERO,'jobs'=>$jobs];
    }
}
