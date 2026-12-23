<?php
declare(strict_types=1);
use App\Cloud\{Control,Store,Fault,Meter,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function denied(callable $f,string $code):bool { try { $f(); return false; } catch (Fault $e) { return $e->getMessage()===$code; } }
$root=sys_get_temp_dir().'/mtr'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$control=Control::init($root.'control');
$projects=new Projects($control,$root,str_repeat('s',64));
$projects->handle('create',['project'=>'mt','env'=>'prod','name'=>'Meter']);
$version=fn()=>$projects->find('mt','prod')['version'];
$app=function (string $slug,array $over) use ($projects,$version) {
    $projects->handle('application',$over+['project'=>'mt','env'=>'prod','version'=>$version(),'app'=>$slug,'edit'=>false,'name'=>$slug,'platform'=>'server','client'=>$slug,'origin'=>'',
        'enabled'=>true,'scopes'=>['config.read'],'daily'=>3,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false]);
    return $projects->platform()->app($projects->find('mt','prod')['id'],$slug);
};
$a=$app('boundary',['daily'=>3,'ai_daily'=>2,'ai_budget'=>1000,'mail_daily'=>1]);
$meter=new Meter($control,$a);
// Requests: exactly `daily` are accepted, the next one is refused.
for ($i=0;$i<3;$i++) $meter->reserve('requests',$a['daily']);
verify(denied(fn()=>$meter->reserve('requests',$a['daily']),'daily_limit'),'request number daily+1 is refused');
// A limit of zero means nothing is allowed (the console prints "not allowed", never "no limit").
$z=$app('zero',[]);
$mz=new Meter($control,$z);
verify(denied(fn()=>$mz->reserve('mail',$z['mail_daily']),'daily_limit'),'mail_daily 0 refuses the first mail');
verify(denied(fn()=>$mz->reserve('ai',$z['ai_daily'],10),'daily_limit'),'ai_daily 0 refuses the first AI call');
// AI budget: the estimate that exactly fills the budget passes, one micro-dollar more fails.
$mb=new Meter($control,$a);
$mb->reserve('ai',$a['ai_daily'],1000);
verify(denied(fn()=>$mb->reserve('ai',$a['ai_daily'],1),'ai_budget'),'budget is spent to the unit');
// An estimate of zero is never accepted.
$b2=$app('est',['ai_daily'=>5,'ai_budget'=>100]);
verify(denied(fn()=>(new Meter($control,$b2))->reserve('ai',5,0),'ai_budget'),'zero estimate refused');
// Events: 40 distinct names a day, the 41st is refused and nothing of that call is stored.
$me=new Meter($control,$a);
for ($i=0;$i<40;$i++) $me->events(['events'=>['ev_'.str_pad((string)$i,2,'0',STR_PAD_LEFT)]]);
verify(denied(fn()=>$me->events(['events'=>['ev_extra']]),'event_limit'),'a batch of only new names beyond the cap is refused');
verify($control->one("SELECT count(*) n FROM usage_daily WHERE app='boundary' AND metric='event.ev_extra'")['n']===0,'refused event not stored');
$me->events(['events'=>['ev_00','ev_00']]);
verify((int)$control->one("SELECT count FROM usage_daily WHERE app='boundary' AND metric='event.ev_00'")['count']===3,'existing names still count after the cap');
// Usage rows are keyed by the UTC day.
verify($control->one('SELECT count(*) n FROM usage_daily WHERE day<>?',[gmdate('Y-m-d')])['n']===0,'rows carry the UTC day');
// A mixed batch is not lost: known names count, only the names beyond the cap are dropped.
$mixed=$me->events(['events'=>['ev_01','ev_extra','ev_02','ev_other','ev_01']]);
verify($mixed==['accepted'=>3,'dropped'=>2],'known names are accepted, new names beyond the cap are dropped');
verify((int)$control->one("SELECT count FROM usage_daily WHERE app='boundary' AND metric='event.ev_01'")['count']===3,'ev_01 counted twice more');
verify($control->one("SELECT count(*) n FROM usage_daily WHERE app='boundary' AND metric='event.ev_other'")['n']===0,'a dropped name is not stored');
verify($me->events(['events'=>['ev_00']])==['accepted'=>1],'a clean batch answers as before');
array_map('unlink',glob($root.'*'));rmdir($root);
echo "PASS meter limits: exact boundary, zero means refused, budget to the unit, event cap, UTC day\n";
