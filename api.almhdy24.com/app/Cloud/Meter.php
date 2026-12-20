<?php

declare(strict_types=1);
namespace App\Cloud;

/** Daily UTC counters. Reserve before outbound I/O without holding a transaction open. */
final class Meter
{
    private string $day;
    public function __construct(private Db $db,private array $app)
    {
        $this->day=gmdate('Y-m-d');
    }

    private function add(string $metric,int $count,int $input=0,int $output=0,int $cost=0,int $failures=0): void
    {
        $this->db->query('INSERT INTO usage_daily VALUES(?,?,?,?,?,?,?,?,?)
            ON CONFLICT(pid,app,day,metric) DO UPDATE SET count=count+excluded.count,
            units_in=units_in+excluded.units_in,units_out=units_out+excluded.units_out,
            cost=cost+excluded.cost,failures=failures+excluded.failures',
            [$this->app['pid'],$this->app['slug'],$this->day,$metric,$count,$input,$output,$cost,$failures]);
    }

    public function reserve(string $metric,int $limit,int $estimate=0,?string $route=null): void
    {
        $this->db->atomic(function () use ($metric,$limit,$estimate,$route) {
            $row=$this->db->one('SELECT count,cost FROM usage_daily WHERE pid=? AND app=? AND day=? AND metric=?',
                [$this->app['pid'],$this->app['slug'],$this->day,$metric]);
            $wait=['retry_after'=>86400-time()%86400];   // counters reset at 00:00 UTC
            if (($row['count']??0)>=$limit) throw new Fault('daily_limit',429,$wait);
            if ($metric==='ai') {
                if (!($estimate>0 && ($row['cost']??0)+$estimate<=$this->app['ai_budget'])) throw new Fault('ai_budget',429,$wait);
            }
            $this->add($metric,1,0,0,$estimate);
            if ($route!==null) $this->add('route.'.$route,1,0,0,$estimate);
            if ($metric==='requests' && (!$row || $row['count']%250===0)) {
                $this->db->query("DELETE FROM usage_daily WHERE rowid IN (SELECT rowid FROM usage_daily WHERE day<? LIMIT 200)",
                    [gmdate('Y-m-d',time()-29*86400)]);
            }
        });
    }

    public function finish(string $metric,bool $failed,int $input=0,int $output=0,int $adjustment=0,?string $route=null): void
    {
        $this->db->atomic(function () use ($metric,$failed,$input,$output,$adjustment,$route) {
            $this->add($metric,0,$input,$output,$adjustment,(int)$failed);
            if ($route!==null) $this->add('route.'.$route,0,$input,$output,$adjustment,(int)$failed);
        });
    }

    public function events(array $in): array
    {
        $events=$in['events']??null;
        Fault::check(is_array($events) && array_is_list($events) && count($events)>=1 && count($events)<=25,'invalid_events');
        foreach ($events as $e) Fault::check(is_string($e) && preg_match('/^[a-z][a-z0-9_]{1,39}$/D',$e),'invalid_event');
        $this->db->atomic(function () use ($events) {
            foreach (array_count_values($events) as $name=>$count) $this->add('event.'.$name,$count);
            $row=$this->db->one("SELECT count(*) n FROM usage_daily WHERE pid=? AND app=? AND day=? AND metric LIKE 'event.%'",
                [$this->app['pid'],$this->app['slug'],$this->day]);
            Fault::check($row['n']<=40,'event_limit',429);
        });
        return ['accepted'=>count($events)];
    }
}
