<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * A fixed set of small files avoids a cache entry per IP and serializes
 * increments across PHP workers. No client identifiers are kept in clear.
 */
final class Budget
{
    public static function check(string $root,string $group,string $client,int $limit): void
    {
        $id=hash('sha256',$group."\0".$client);
        $path=$root.'rate-'.substr($id,0,2);
        $file=fopen($path,'c+');
        Fault::check($file,'busy',503);
        try {
            Fault::check(flock($file,LOCK_EX|LOCK_NB),'busy',503);
            $now=time();
            $raw=stream_get_contents($file,65536);
            $rows=$raw===''?[]:json_decode($raw,true,4,JSON_THROW_ON_ERROR);
            foreach ($rows as $key=>$row) {
                if ($row[0]<=$now) unset($rows[$key]);
            }
            $rows[$id] ??= [$now+60,0];
            if (count($rows)>256) throw new Fault('too_many',429,['retry_after'=>60]);
            if (++$rows[$id][1]>$limit) throw new Fault('too_many',429,['retry_after'=>max(1,$rows[$id][0]-$now)]);
            $content=json_encode($rows,JSON_THROW_ON_ERROR);
            rewind($file);
            Fault::check(fwrite($file,$content)===strlen($content)
                && ftruncate($file,strlen($content)) && fflush($file),'busy',503);
        } finally {
            fclose($file);
        }
    }
}
