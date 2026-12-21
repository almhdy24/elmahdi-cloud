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
            // The critical section is microseconds, so wait briefly for a parallel request instead of failing it with a 503.
            $locked=false;
            for ($try=0;$try<60 && !($locked=flock($file,LOCK_EX|LOCK_NB));$try++) usleep(5000);
            Fault::check($locked,'busy',503);
            $now=time();
            $raw=stream_get_contents($file,65536);
            // A file cut short by a crash or a full disk must not lock a whole bucket out: start it again.
            $rows=json_decode($raw===false || $raw==='' ? '[]' : $raw,true,4);
            if (!is_array($rows)) $rows=[];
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

    /** Read-only view of one bucket for the owner diagnostic: requests counted in the current minute and seconds until it resets. */
    public static function peek(string $root,string $group,string $client): ?array
    {
        $id=hash('sha256',$group."\0".$client);
        $path=$root.'rate-'.substr($id,0,2);
        if (!is_file($path)) return null;
        $rows=json_decode((string)file_get_contents($path),true,4);
        $row=is_array($rows) ? ($rows[$id] ?? null) : null;
        if (!is_array($row) || $row[0]<=time()) return null;
        return ['used'=>(int)$row[1],'resets_in'=>$row[0]-time()];
    }
}
