<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Owner download of one environment backup. The backup is chosen by the SHA-256 the owner saw in the console, the digest is
 * recomputed from the same open handle that is then streamed (so a backup rotated away mid-download is still sent whole and
 * the checksum always describes the bytes that were sent), and nothing is buffered in memory.
 */
final class BackupDownload
{
    private const CHUNK=65536;

    /**
     * @param list<string> $files kept backups of one environment
     * @return array{handle:resource,digest:string,bytes:int,created:int}
     */
    public static function open(array $files,string $digest): array
    {
        Fault::check(preg_match('/^[a-f0-9]{64}$/D',$digest)===1,'wrong_digest');
        foreach ($files as $file) {
            $h=@fopen($file,'rb');
            if ($h===false) continue;
            $stat=fstat($h);
            $ctx=hash_init('sha256');
            hash_update_stream($ctx,$h);
            if (hash_equals(hash_final($ctx),$digest) && $stat!==false && rewind($h)) {
                return ['handle'=>$h,'digest'=>$digest,'bytes'=>(int)$stat['size'],'created'=>(int)$stat['mtime']];
            }
            fclose($h);
        }
        throw new Fault('wrong_digest',409);
    }

    /** Writes the handle to the output in chunks, renewing the time limit as it goes, and closes it. Returns the bytes sent. */
    public static function stream($handle,?callable $write=null): int
    {
        $write??=static function (string $chunk): void { echo $chunk; flush(); };
        $sent=0;
        while (!feof($handle)) {
            $chunk=fread($handle,self::CHUNK);
            if ($chunk===false || $chunk==='') break;
            @set_time_limit(60);   // a slow phone connection must not hit the 30 s request limit mid-download
            $write($chunk);
            $sent+=strlen($chunk);
        }
        fclose($handle);
        return $sent;
    }
}
