<?php
declare(strict_types=1);
// D5 to D8: event properties, unique installations, version split, daily actives, retention and funnels, from aggregates only.
// No raw installation key is stored (HMAC), nothing per event is kept beyond bounded counters.
use App\Cloud\{Analytics,Control,EventInsights,Fault,Meter,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function code(callable $f):string { try { $f(); return 'ok'; } catch (Fault $e) { return $e->getMessage(); } }
$root=sys_get_temp_dir().'/evi'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
try {
    $control=Control::init($root.'control');
    $projects=new Projects($control,$root,str_repeat('s',64));
    $projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
    $v=fn()=>['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version']];
    $projects->handle('application',$v()+['app'=>'demo','edit'=>false,'name'=>'Demo','platform'=>'android','client'=>'com.x.demo','origin'=>'','enabled'=>true,
        'scopes'=>['config.read','events.write'],'daily'=>100000,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false]);
    $p=$projects->find('shop','prod');$app=$projects->platform()->app($p['id'],'demo');
    $day0=strtotime('2026-12-01 10:00 UTC');
    $at=fn(int $d)=>new EventInsights($control,str_repeat('s',64),$day0+$d*86400);
    $inst=fn(int $i)=>hash('sha256','install-'.$i);
    // Parsing: plain names (as before) and objects with properties; bad properties are refused.
    [$names,$events]=EventInsights::parse(['events'=>['app_open',['name'=>'purchase','props'=>['plan'=>'pro','amount'=>3,'trial'=>true]]]]);
    verify($names===['app_open','purchase'] && $events[1]['props']===['plan'=>'pro','amount'=>'3','trial'=>'true'],'parse');
    verify(code(fn()=>EventInsights::parse(['events'=>[['name'=>'x1','props'=>['Bad Key'=>'v']]]]))==='invalid_event','bad property key');
    verify(code(fn()=>EventInsights::parse(['events'=>[['name'=>'x1','props'=>['a'=>1,'b'=>2,'c'=>3,'d'=>4,'e'=>5,'f'=>6]]]]))==='invalid_event','at most 5 properties');
    verify(code(fn()=>EventInsights::parse(['events'=>[['name'=>'x1','props'=>['a'=>['nested']]]]]))==='invalid_event','flat values only');
    verify(code(fn()=>EventInsights::parse(['events'=>['ok_name'],'version'=>'v1']))==='invalid_version' && EventInsights::parse(['events'=>['a1'],'version'=>'1.6.2+38'])[2]==='1.6.2','version');
    // Recording goes through the meter first (names over the daily cap are dropped there and not recorded here).
    $send=function (int $d,int $i,array $body) use ($at,$app,$control,$inst) {
        [$names,$events,$version]=EventInsights::parse($body);
        $day=gmdate('Y-m-d',strtotime('2026-12-01 UTC')+$d*86400);
        foreach (array_count_values($names) as $n=>$c) $control->query("INSERT INTO usage_daily VALUES(?,?,?,?,?,0,0,0,0) ON CONFLICT(pid,app,day,metric) DO UPDATE SET count=count+excluded.count",[$app['pid'],$app['slug'],$day,'event.'.$n,$c]);
        $at($d)->record($app,$events,$i<0?'':$inst($i),$version);
    };
    // Day 0: 10 new installations open the app; 6 start a trial; 3 buy. One buys without a trial first (not in the funnel order).
    for ($i=0;$i<10;$i++) $send(0,$i,['events'=>['app_open'],'version'=>$i<7?'1.6.2+38':'1.6.1']);
    for ($i=0;$i<6;$i++) $send(0,$i,['events'=>['trial_start']]);
    for ($i=0;$i<3;$i++) $send(0,$i,['events'=>[['name'=>'purchase','props'=>['plan'=>$i?'pro':'basic']]]]);
    $send(0,9,['events'=>[['name'=>'purchase','props'=>['plan'=>'pro']]]]);
    $send(0,9,['events'=>['app_open']]);   // same installation again the same day
    // Day 1: 4 come back; day 7: 2 come back. A 1000-installation burst on day 2 tests the unique estimate.
    for ($i=0;$i<4;$i++) $send(1,$i,['events'=>['app_open']]);
    for ($i=0;$i<2;$i++) $send(7,$i,['events'=>['app_open']]);
    for ($i=100;$i<1100;$i++) $send(2,$i,['events'=>['app_open']]);
    $send(2,-1,['events'=>['app_open']]);   // no installation key: counted, not in actives or uniques
    $rows=$control->rows('SELECT * FROM ev_installs');
    foreach ($rows as $r) verify(strlen($r['inst'])===64 && !in_array($r['inst'],[$inst(0),$inst(1)],true),'installation keys are stored only as HMAC');
    $report=Analytics::report($control,$p,['from'=>'2026-12-01','to'=>'2026-12-10','event'=>'purchase','funnel'=>['app_open','trial_start','purchase']]);
    $ins=$report['insights'];
    $active=array_column($ins['active'],null,'day');
    verify($active['2026-12-01']['active']===10 && $active['2026-12-01']['new']===10 && $active['2026-12-02']['active']===4 && $active['2026-12-02']['new']===0,'daily actives exact '.json_encode($ins['active']));
    verify($active['2026-12-03']['new']===1000,'1000 new installs on day 2');
    $u=array_column($ins['uniques'],'uniques','name');
    verify($u['purchase']===4 && $u['trial_start']===6,'small uniques are exact (linear counting) '.json_encode($u));
    verify(abs($u['app_open']-1010)/1010<0.12,'app_open uniques estimated within 12% ('.$u['app_open'].' for 1010)');
    $props=array_column(array_filter($ins['props'],fn($r)=>$r['prop']==='plan'),'count','value');
    verify($props===['pro'=>3,'basic'=>1],'purchase plan property '.json_encode($ins['props']));
    $report2=Analytics::report($control,$p,['from'=>'2026-12-01','to'=>'2026-12-10','event'=>'app_open']);
    $vers=array_column($report2['insights']['versions'],'count','version');
    verify(($vers['1.6.2']??0)===7 && ($vers['1.6.1']??0)===3,'version split, +build dropped '.json_encode($vers));
    $cohort=array_column($ins['retention'],null,'day')['2026-12-01'];
    verify($cohort['size']===10 && $cohort['d1']===4 && $cohort['d7']===2,'retention day 1 and day 7 '.json_encode($cohort));
    verify($ins['funnel']===[['name'=>'app_open','count'=>1010],['name'=>'trial_start','count'=>6],['name'=>'purchase','count'=>3]],'ordered funnel '.json_encode($ins['funnel']));
    // Caps: at most 50 values per property a day; more go to (other).
    for ($i=0;$i<55;$i++) $send(3,$i,['events'=>[['name'=>'screen','props'=>['id'=>'s'.$i]]]]);
    $vals=$control->rows("SELECT value,count FROM ev_props WHERE name='screen' AND prop='id'");
    verify(count($vals)===51 && array_column($vals,'count','value')['(other)']===5,'value cap with (other)');
    echo "PASS event insights: properties, version split, exact daily actives, unique estimate, retention, ordered funnel, HMAC only\n";
} finally {
    foreach (glob($root.'*') as $f) unlink($f);
    rmdir($root);
}
