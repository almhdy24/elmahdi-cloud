<?php

declare(strict_types=1);
namespace App\Cloud;

/** Owner-only, subscription-wide totals for the local storage managed by this installation. */
final class DiskUsage
{
    private const DEFAULTS=['budget_mb'=>null,'external_mb'=>0,'warn_pct'=>80,'crit_pct'=>95,'version'=>0];
    private const MIB=1048576;

    public function __construct(private Store $db,private string $root,private ?string $logs=null,
        private ?\Closure $clock=null) {}

    private function install(): void
    {
        if ($this->db->one("SELECT 1 FROM sqlite_master WHERE type='table' AND name='disk_cache'")) return;
        $this->db->atomic(function () {
            $this->db->query('CREATE TABLE IF NOT EXISTS disk_settings(id INTEGER PRIMARY KEY CHECK(id=1),
                budget_mb INTEGER NOT NULL,external_mb INTEGER NOT NULL,warn_pct INTEGER NOT NULL,
                crit_pct INTEGER NOT NULL,version INTEGER NOT NULL)');
            $this->db->query('CREATE TABLE IF NOT EXISTS disk_history(day TEXT PRIMARY KEY,bytes INTEGER NOT NULL)');
            $this->db->query('CREATE TABLE IF NOT EXISTS disk_cache(id INTEGER PRIMARY KEY CHECK(id=1),
                measured_at INTEGER NOT NULL, snapshot TEXT NOT NULL)');
        });
    }

    private function settings(): array
    {
        return $this->db->one('SELECT budget_mb,external_mb,warn_pct,crit_pct,version FROM disk_settings WHERE id=1')??self::DEFAULTS;
    }

    public function save(string $pid,array $in): array
    {
        $this->install();
        foreach (['budget_mb'=>[1,1048576],'external_mb'=>[0,1048576],'warn_pct'=>[50,99],'crit_pct'=>[51,100]] as $key=>[$min,$max]) {
            $value=$in[$key]??null;
            Fault::check(is_int($value) && $value>=$min && $value<=$max,'invalid_budget');
        }
        Fault::check($in['crit_pct']>$in['warn_pct'],'invalid_budget');
        return $this->db->atomic(function () use ($pid,$in) {
            $version=$this->settings()['version'];
            Fault::check(($in['version']??0)===$version,'stale',409);
            $this->db->query('INSERT OR REPLACE INTO disk_settings VALUES(1,?,?,?,?,?)',
                [$in['budget_mb'],$in['external_mb'],$in['warn_pct'],$in['crit_pct'],$version+1]);
            $this->db->query("INSERT INTO audit(pid,action,created) VALUES(?,'disk-settings',?)",[$pid,time()]);
            return ['settings'=>$this->settings()];
        });
    }

    public function read(array $in): array
    {
        $this->install();
        $refresh=$in['refresh']??false;
        $only=$in['cached_only']??false;
        Fault::check(is_bool($refresh) && is_bool($only));
        $cache=$this->db->one('SELECT measured_at,snapshot FROM disk_cache WHERE id=1');
        if ($only || ($cache && (!$refresh || time()-$cache['measured_at']<=60))) {
            if (!$cache) return ['cached'=>false];
            $result=$this->present(json_decode($cache['snapshot'],true,32,JSON_THROW_ON_ERROR));
            return $only?array_intersect_key($result,array_flip(['measured_at','partial','settings','total_bytes'])):$result;
        }

        $lock=@fopen($this->root.'disk.lock','c');
        Fault::check($lock,'disk_busy',503);
        try {
            Fault::check(flock($lock,LOCK_EX|LOCK_NB),'disk_busy',503);
            $cache=$this->db->one('SELECT measured_at,snapshot FROM disk_cache WHERE id=1');
            if ($cache && time()-$cache['measured_at']<=60) {
                $snapshot=json_decode($cache['snapshot'],true,32,JSON_THROW_ON_ERROR);
            } else {
                $snapshot=(new DiskMeasurement($this->db,$this->root,$this->logs,$this->clock))->measure();
                $this->db->atomic(function () use ($snapshot) {
                    $time=$snapshot['measured_at'];
                    $this->db->query('INSERT OR REPLACE INTO disk_cache VALUES(1,?,?)',
                        [$time,json_encode($snapshot,JSON_THROW_ON_ERROR)]);
                    // Never turn an incomplete scan into a false drop in the trend.
                    if (!$snapshot['partial']) {
                        $total=$snapshot['local_bytes']+$this->settings()['external_mb']*self::MIB;
                        $this->db->query('INSERT OR REPLACE INTO disk_history VALUES(?,?)',[gmdate('Y-m-d',$time),$total]);
                    }
                    $this->db->query('DELETE FROM disk_history WHERE day<?',[gmdate('Y-m-d',$time-89*86400)]);
                });
            }
            return $this->present($snapshot);
        } finally {
            fclose($lock);
        }
    }

    private function present(array $snapshot): array
    {
        $settings=$this->settings();
        return $snapshot+['settings'=>$settings,'total_bytes'=>$snapshot['local_bytes']+$settings['external_mb']*self::MIB,
            'history'=>$this->db->rows('SELECT day,bytes FROM disk_history ORDER BY day')];
    }
}
