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

    // One scope covers coupled counters, AI adjustments and daily event cardinality.
    public function transaction(callable $work): mixed
    {
        return $this->db instanceof MysqlStore
            ? $this->db->metered($this->app, $work)
            : $this->db->atomic($work);
    }

    private function add(string $metric,int $count,int $input=0,int $output=0,int $cost=0,int $failures=0): void
    {
        $this->db->query('INSERT INTO usage_daily VALUES(?,?,?,?,?,?,?,?,?)
            ON CONFLICT(pid,app,day,metric) DO UPDATE SET count=count+excluded.count,
            units_in=units_in+excluded.units_in,units_out=units_out+excluded.units_out,
            cost=cost+excluded.cost,failures=failures+excluded.failures',
            [$this->app['pid'],$this->app['slug'],$this->day,$metric,$count,$input,$output,$cost,$failures]);
    }

    /**
     * Licence checks, config and flags: counted on their own `requests.core` counter (capped at the app's daily allowance) and
     * still shown in `requests`. Other services, or a flood on them, can therefore never use up what these reads need.
     */
    public function reserveCore(int $limit): void
    {
        $this->reserve('requests.core',$limit,0,null,'requests');
    }

    /** One atomic statement, independent of admission counters and named locks. */
    public function response(string $service,int $status): void
    {
        $scope=[$this->app['pid'],$this->app['slug'],$this->day];
        $this->db->query('INSERT INTO usage_daily(pid,app,day,metric,count,units_in,units_out,cost,failures)
            VALUES(?,?,?,?,1,0,0,0,0),(?,?,?,?,1,0,0,0,0)
            ON CONFLICT(pid,app,day,metric) DO UPDATE SET count=count+1',
            [...$scope,'svc.'.$service,...$scope,'status.'.intdiv($status,100).'xx']);
    }

    /** One refused request of this app today, by code (`refused.daily_limit`, `refused.too_many`, ...). Never fails the caller. */
    public function refused(string $code): void
    {
        if (preg_match('/^[a-z_]{1,40}$/D',$code)!==1) return;
        try {
            $this->transaction(fn()=>$this->add('refused.'.$code,1));
        } catch (\Throwable) {
            // Bookkeeping only: the refusal itself is what the client must see.
        }
    }

    public function reserve(string $metric,int $limit,int $estimate=0,?string $route=null,?string $also=null): void
    {
        $this->transaction(function () use ($metric,$limit,$estimate,$route,$also) {
            $row=$this->db->one('SELECT count,cost FROM usage_daily WHERE pid=? AND app=? AND day=? AND metric=?',
                [$this->app['pid'],$this->app['slug'],$this->day,$metric]);
            $wait=['retry_after'=>86400-time()%86400];   // counters reset at 00:00 UTC
            if (($row['count']??0)>=$limit) throw new Fault('daily_limit',429,$wait);
            if ($metric==='ai') {
                if (!($estimate>0 && ($row['cost']??0)+$estimate<=$this->app['ai_budget'])) throw new Fault('ai_budget',429,$wait);
            }
            $this->add($metric,1,0,0,$estimate);
            if ($route!==null) $this->add('route.'.$route,1,0,0,$estimate);
            if ($also!==null) $this->add($also,1);
            if (($metric==='requests' || $also==='requests') && (!$row || $row['count']%250===0)) {
                $this->db->query("DELETE FROM usage_daily WHERE rowid IN (SELECT rowid FROM usage_daily WHERE day<? LIMIT 200)",
                    [gmdate('Y-m-d',time()-29*86400)]);
            }
        });
    }

    public function finish(string $metric,bool $failed,int $input=0,int $output=0,int $adjustment=0,?string $route=null): void
    {
        $this->transaction(function () use ($metric,$failed,$input,$output,$adjustment,$route) {
            $this->add($metric,0,$input,$output,$adjustment,(int)$failed);
            if ($route!==null) $this->add('route.'.$route,0,$input,$output,$adjustment,(int)$failed);
        });
    }

    public function events(array $in): array
    {
        $events=$in['events']??null;
        Fault::check(is_array($events) && array_is_list($events) && count($events)>=1 && count($events)<=25,'invalid_events');
        foreach ($events as $e) Fault::check(is_string($e) && preg_match('/^[a-z][a-z0-9_]{1,39}$/D',$e),'invalid_event');
        $accepted=0;
        $dropped=0;
        $this->transaction(function () use ($events,&$accepted,&$dropped) {
            // At most 40 distinct names a day. A name already counted today always passes; a new name passes while there is room.
            // Names beyond the cap are dropped one by one, so the valid names of the same batch are never lost with them.
            $known=array_column($this->db->rows("SELECT metric FROM usage_daily WHERE pid=? AND app=? AND day=? AND metric LIKE 'event.%'",
                [$this->app['pid'],$this->app['slug'],$this->day]),'metric');
            $room=40-count($known);
            $seen=array_flip($known);
            $take=[];
            foreach ($events as $name) {
                $metric='event.'.$name;
                if (!isset($seen[$metric])) {
                    if ($room<=0) { $dropped++; continue; }
                    $room--;
                    $seen[$metric]=true;
                }
                $take[$name]=($take[$name] ?? 0)+1;
                $accepted++;
            }
            // Nothing could be counted: the same answer as before, so the client knows the whole batch was refused.
            if ($accepted===0) throw new Fault('event_limit',429);
            foreach ($take as $name=>$count) $this->add('event.'.$name,$count);
        });
        return ['accepted'=>$accepted]+($dropped>0?['dropped'=>$dropped]:[]);
    }
}
