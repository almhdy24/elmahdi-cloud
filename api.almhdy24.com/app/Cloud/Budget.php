<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * A fixed set of small files avoids a cache entry per IP and serializes
 * increments across PHP workers. No client identifiers are kept in clear.
 */
final class Budget
{
    /** Counts one request. Over the limit answers 429 for this client only. */
    public static function check(string $root,string $group,string $client,int $limit): void
    {
        [$count,$reset]=self::bump($root,$group,$client);
        if ($count>$limit) throw new Fault('too_many',429,['retry_after'=>max(1,$reset-time())]);
    }

    /**
     * A soft shared cap: up to $free requests a minute cost nothing, above that every request is delayed (40 ms per request over,
     * at most 2000 ms) instead of refused, and only above $hard does it refuse. Used for the owner sign-in so that
     * a flood from a few addresses slows everybody down but can never shut the real owner out.
     * @return int milliseconds the caller should wait before doing the expensive check
     */
    public static function soft(string $root,string $group,string $client,int $free,int $hard): int
    {
        [$count,$reset]=self::bump($root,$group,$client);
        if ($count>$hard) throw new Fault('too_many',429,['retry_after'=>max(1,$reset-time())]);
        return $count>$free ? min(2000,($count-$free)*40) : 0;
    }

    /** @return array{0:int,1:int} requests counted in this client's current minute (this one included) and when it ends */
    private static function bump(string $root,string $group,string $client): array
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
                if (!is_array($row) || $row[0]<=$now) unset($rows[$key]);
            }
            $rows[$id] ??= [$now+60,0];
            // Many distinct clients landing in one file must never refuse the others (audit F-10): the entries that end soonest are forgotten.
            if (count($rows)>256) {
                $others=array_filter($rows,static fn($k)=>$k!==$id,ARRAY_FILTER_USE_KEY);
                uasort($others,static fn($a,$b)=>$a[0]<=>$b[0]);
                foreach (array_slice(array_keys($others),0,count($rows)-256) as $drop) unset($rows[$drop]);
            }
            $count=++$rows[$id][1];
            $reset=$rows[$id][0];
            $content=json_encode($rows,JSON_THROW_ON_ERROR);
            rewind($file);
            Fault::check(fwrite($file,$content)===strlen($content)
                && ftruncate($file,strlen($content)) && fflush($file),'busy',503);
            return [$count,$reset];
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
