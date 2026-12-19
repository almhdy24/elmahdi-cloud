<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Crash reports from the apps. Identical crashes are folded into one row with a counter. Apps must not send personal
 * data; the server only keeps what it validates here and never logs the text.
 */
final class Crashes
{
    private const DAILY=200;     // reports per app per day
    private const KEEP=100;      // distinct crashes kept per app

    public function __construct(private Store $db) {}

    private function table(): void
    {
        // Forward-only and idempotent: older databases gain the table on first use.
        $this->db->query('CREATE TABLE IF NOT EXISTS crashes(pid TEXT NOT NULL,app TEXT NOT NULL,fingerprint TEXT NOT NULL,message TEXT NOT NULL,stack TEXT NOT NULL,
            version TEXT NOT NULL,platform TEXT NOT NULL,total INTEGER NOT NULL,first INTEGER NOT NULL,last INTEGER NOT NULL,PRIMARY KEY(pid,app,fingerprint))');
        $this->db->query('CREATE TABLE IF NOT EXISTS crash_days(pid TEXT NOT NULL,app TEXT NOT NULL,day TEXT NOT NULL,total INTEGER NOT NULL,PRIMARY KEY(pid,app,day))');
    }

    public function report(array $app,array $in): array
    {
        Fault::check(!array_diff(array_keys($in),['message','stack','version']),'invalid_crash');
        $message=Fault::text($in['message'] ?? '',300);
        $stack=Fault::text($in['stack'] ?? '',4000,true);
        $version=$in['version'] ?? '';
        Fault::check(is_string($version) && preg_match('/^\d{1,6}(\.\d{1,6}){0,3}$/D',$version),'invalid_version');
        $this->table();
        $pid=$app['pid'];
        $slug=$app['slug'];
        // The first lines of the stack identify the crash; line and column noise below them does not.
        $top=implode("\n",array_slice(preg_split('/\R/',$stack),0,4));
        $fingerprint=hash('sha256',$slug."\0".$version."\0".$message."\0".$top);
        $now=time();
        $day=gmdate('Y-m-d',$now);
        return $this->db->atomic(function () use ($pid,$slug,$app,$message,$stack,$version,$fingerprint,$now,$day) {
            $this->db->query('DELETE FROM crash_days WHERE day<?',[gmdate('Y-m-d',$now-7*86400)]);
            $this->db->query('INSERT OR IGNORE INTO crash_days VALUES(?,?,?,0)',[$pid,$slug,$day]);
            $count=$this->db->one('SELECT total FROM crash_days WHERE pid=? AND app=? AND day=?',[$pid,$slug,$day])['total'];
            if ($count>=self::DAILY) throw new Fault('too_many',429,['retry_after'=>86400-$now%86400]);
            $this->db->query('UPDATE crash_days SET total=total+1 WHERE pid=? AND app=? AND day=?',[$pid,$slug,$day]);
            $changed=$this->db->query('UPDATE crashes SET total=total+1,last=? WHERE pid=? AND app=? AND fingerprint=?',[$now,$pid,$slug,$fingerprint])->rowCount();
            if (!$changed) {
                $this->db->query('INSERT INTO crashes VALUES(?,?,?,?,?,?,?,1,?,?)',[$pid,$slug,$fingerprint,$message,$stack,$version,$app['platform'],$now,$now]);
                $this->db->query('DELETE FROM crashes WHERE pid=? AND app=? AND fingerprint NOT IN
                    (SELECT fingerprint FROM crashes WHERE pid=? AND app=? ORDER BY last DESC LIMIT '.self::KEEP.')',[$pid,$slug,$pid,$slug]);
            }
            return ['accepted'=>true,'new'=>!$changed];
        });
    }

    /** Newest crashes first, for the console. */
    public static function list(Store $db,string $pid): array
    {
        if (!$db->one("SELECT 1 FROM sqlite_master WHERE name='crashes'")) return [];
        return $db->rows('SELECT app,fingerprint,message,stack,version,platform,total,first,last FROM crashes WHERE pid=? ORDER BY last DESC LIMIT 50',[$pid]);
    }
}
