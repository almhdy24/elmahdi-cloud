<?php
declare(strict_types=1);
use App\Cloud\{Control,Store,Projects,Fault};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v):void { if (!$v) throw new RuntimeException('assertion failed'); }
$root=sys_get_temp_dir().'/report-'.bin2hex(random_bytes(8)).'/';
mkdir($root,0700);
try {
    $db=Control::init($root.'control');
    $p=new Projects($db,$root);
    foreach ([['example','dev'],['example','prod'],['separate','prod']] as [$project,$env]) {
        $p->handle('create',compact('project','env')+['name'=>'Example']);
        $id=$p->find($project,$env)['id'];
        foreach (['first','second'] as $slug) {
            $p->platform()->saveApp($id,$slug,['name'=>$slug,'platform'=>'android','client'=>'app.'.$slug,'enabled'=>true,
                'daily'=>500,'storage_mb'=>1,'ai_daily'=>1,'ai_budget'=>50000,'mail_daily'=>5,'scopes'=>['events.write']]);
        }
        $db->atomic(function () use ($id,$db,$project,$env) {
            $insert=fn($app,$day,$metric,$n,$cost=0)=>$db->query('INSERT INTO usage_daily VALUES(?,?,?,?,?,0,0,?,0)',[$id,$app,$day,$metric,$n,$cost]);
            $insert('first',gmdate('Y-m-d'),'requests',$project==='separate'?999:($env==='prod'?33:5));
            if ($env==='prod') return;
            $insert('first',gmdate('Y-m-d'),'ai',2,10000);
            $insert('first',gmdate('Y-m-d'),'route.test',2,10000);
            for ($d=0;$d<30;$d++) {
                for ($k=0;$k<40;$k++) {
                    $day=gmdate('Y-m-d',time()-86400*$d);
                    $insert('first',$day,'event.alpha'.$k,1);
                    $insert('second',$day,'event.beta'.$k,2);
                }
            }
        });
    }
    $params=['project'=>'example','env'=>'dev','section'=>'analytics'];
    $get=fn($report)=>$p->handle('view',$params+compact('report'))['report'];
    $all=$get([]);
    verify(array_column($all['environments'],'requests','env')===['dev'=>5,'prod'=>33]);
    verify(array_sum(array_column($all['rows'],'cost'))===10000);
    verify(count($all['events'])===50 && $all['more'] && count($get(['offset'=>50])['events'])===30);
    verify(array_sum(array_column($all['rows'],'events'))===840);
    verify(array_sum(array_column($get(['from'=>$all['minimum']])['rows'],'events'))===3600);
    verify(array_sum(array_column($get(['app'=>'first','from'=>$all['today']])['rows'],'events'))===40);
    verify(array_sum(array_column($get(['event'=>'beta1'])['daily'],'count'))===14);
    verify(count($p->handle('view',$params)['usage'])===1500);
    foreach ([['from'=>'1900-01-01'],['app'=>'unknown'],['to'=>'invalid'],['offset'=>-1]] as $filter) {
        try {$get($filter);verify(false);}catch(Fault $e){ verify($e->getCode()===422); }
    }
    echo "PASS Analytics 2400 event rows, 30 days, daily UTC, app filtering, environment comparison, project isolation, AI totals and pagination\n";
} finally {
    foreach (glob($root.'*') as $f) unlink($f);
    rmdir($root);
}
