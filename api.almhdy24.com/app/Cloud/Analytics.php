<?php

declare(strict_types=1);
namespace App\Cloud;

/** Bounded owner report. The usage list retains its existing response format. */
final class Analytics
{
    public static function report(Db $db,array $project,array $in): array
    {
        $today=gmdate('Y-m-d');
        $minimum=gmdate('Y-m-d',time()-29*86400);
        $from=$in['from']??gmdate('Y-m-d',time()-6*86400);
        $to=$in['to']??$today;
        foreach ([$from,$to] as $date) {
            Fault::check(is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$match)
                && checkdate((int)$match[2],(int)$match[3],(int)$match[1]),'invalid_range');
        }
        Fault::check($from>=$minimum && $from<=$to && $to<=$today,'invalid_range');
        $app=($in['app']??'')===''?'':Fault::slug($in['app']);
        $offset=Platform::number($in+['offset'=>0],'offset',0,20000);
        $params=[$project['id'],$from,$to];
        $where='pid=? AND day BETWEEN ? AND ?';
        if ($app!=='') {
            Fault::check($db->one('SELECT 1 FROM apps WHERE pid=? AND slug=?',[$project['id'],$app]),'unknown_app');
            $where.=' AND app=?';
            $params[]=$app;
        }
        $columns="sum(CASE WHEN metric='requests' THEN count ELSE 0 END) requests,
            sum(CASE WHEN metric GLOB 'event.*' THEN count ELSE 0 END) events,
            sum(CASE WHEN metric='ai' THEN count ELSE 0 END) ai,
            sum(CASE WHEN metric='ai' THEN cost ELSE 0 END) cost,
            sum(CASE WHEN metric='ai' THEN failures ELSE 0 END) failures,
            sum(CASE WHEN metric='ai' THEN units_in ELSE 0 END) input,
            sum(CASE WHEN metric='ai' THEN units_out ELSE 0 END) output";
        $metrics="(metric IN ('requests','ai') OR metric GLOB 'event.*')";
        $rows=$db->rows("SELECT app,day,$columns FROM usage_daily WHERE $where AND $metrics
            GROUP BY app,day ORDER BY day DESC,app",$params);
        $events=$db->rows("SELECT substr(metric,7) name,sum(count) total,max(day) latest FROM usage_daily
            WHERE $where AND metric GLOB 'event.*' GROUP BY metric ORDER BY total DESC,metric LIMIT 51 OFFSET $offset",$params);
        $event=$in['event']??'';
        $daily=[];
        if ($event!=='') {
            Fault::check(is_string($event) && preg_match('/^[a-z][a-z0-9_]{1,39}$/D',$event),'invalid_event');
            $daily=$db->rows("SELECT day,app,count FROM usage_daily WHERE $where AND metric=? ORDER BY day DESC,app",
                [...$params,'event.'.$event]);
        }
        // Only compare environments belonging to the selected project. Never expose other projects' traffic.
        $environments=$db->rows("SELECT p.env,$columns FROM projects p LEFT JOIN usage_daily u
            ON u.pid=p.id AND u.day BETWEEN ? AND ? AND $metrics WHERE p.project=? ".($db->hasColumn('projects','trashed_at')?'AND p.trashed_at IS NULL ':'')."GROUP BY p.env ORDER BY p.env",
            [$from,$to,$project['project']]);
        // D5 to D8 (additive): daily actives, uniques, properties and versions of the chosen event, retention, ordered funnel.
        $funnel=$in['funnel']??[];
        Fault::check(is_array($funnel) && array_is_list($funnel) && count($funnel)<=5,'invalid_funnel');
        $insights=EventInsights::report($db,$project['id'],$from,$to,$app,is_string($event)?$event:'',$funnel);
        return compact('from','to','today','minimum','app','offset','rows','environments','event','daily')+
            ['more'=>count($events)>50,'events'=>array_slice($events,0,50)]+($insights!==null?['insights'=>$insights]:[]);
    }
}
