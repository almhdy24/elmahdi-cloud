<?php
declare(strict_types=1);
use App\Cloud\{Control,DiskMeasurement,DiskUsage,Fault,Owner,Projects,StoragePolicy,Store};
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
umask(0077);
function checkDisk(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function diskFault(string $code,int $status,callable $work): void {
    try { $work(); } catch (Fault $e) {
        checkDisk($e->getMessage()===$code && $e->getCode()===$status,$code);
        return;
    }
    throw new RuntimeException('missing '.$code);
}
$root=sys_get_temp_dir().'/disk-'.bin2hex(random_bytes(8)).'/';
mkdir($root,0700);
try {
    $db=Control::init($root.'control.sqlite');
    $projects=new Projects($db,$root);
    $scope=['project'=>'example','env'=>'test'];
    $projects->handle('create',$scope+['type'=>'other','name'=>'Example']);
    $p=$projects->find(...$scope);
    $pid=$p['id'];
    foreach (['alpha'=>false,'beta'=>true] as $slug=>$shared) {
        $projects->handle('application',$scope+['version'=>$projects->find(...$scope)['version'],
            'app'=>$slug,'name'=>$slug,'client'=>'app.'.$slug,'platform'=>'android','share_auth'=>true,'share_data'=>$shared,
            'daily'=>20,'storage_mb'=>1,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'enabled'=>true,'scopes'=>['files.read']]);
        $app=$projects->platform()->app($pid,$slug);
        $store=$projects->storeFor($p,$app,'data');
        $store->query('INSERT INTO files VALUES(?,?,?,?,?,?,?,?,?)',
            [$slug,'private','sensitive.txt','','text/plain',strlen($slug),0,$slug,time()]);
        if ($shared) StoragePolicy::attribute($store,$slug,$slug);
        $db->query('INSERT INTO usage_daily VALUES(?,?,?,?,?,?,?,?,?)',[$pid,$slug,gmdate('Y-m-d'),'calls',4,5,8,0,1]);
    }
    $db->query('INSERT OR REPLACE INTO email_settings VALUES(?,?,?,?,?,?,?)',[$pid,'alpha','off','',6,0,'{}']);
    $db->query('INSERT INTO remote_files VALUES(?,?,?,?,?,?,?,?,?,?)',['obj',$pid,'alpha','private','sensitive.txt','text/plain',9876543,'','ready',time()]);
    file_put_contents($root.$pid.'.backup','example');
    file_put_contents($root.'local.log','private');
    $usage=new DiskUsage($db,$root);
    checkDisk($usage->read(['cached_only'=>true])===['cached'=>false],'cache miss');
    clearstatcache();
    $expected=array_sum(array_map('filesize',glob($root.'*')));
    $scan=(new DiskMeasurement($db,$root))->measure();
    checkDisk(!$scan['partial'],'complete '.implode(',',$scan['errors']));
    checkDisk($scan['local_bytes']===$expected && array_sum(array_column($scan['categories'],'bytes'))===$expected,'byte conservation');
    $categories=array_column($scan['categories'],'bytes','key');
    checkDisk($categories['files']===9 && $categories['backups']===7 && (getenv('database.default.hostname')!==false || ($categories['analytics']>0 && $categories['mail']>0)),'categories');
    $project=$scan['projects'][0];
    checkDisk($project['bytes']===array_sum($project['by_category']) &&
        $project['bytes']===$project['unattributed_bytes']+array_sum(array_column($project['apps'],'bytes')),'project total');
    checkDisk(count($project['apps'])===2 && $scan['remote'][0]['bytes']===9876543,'R2 separate');
    foreach ($project['apps'] as $app) {
        checkDisk($app['by_category']['files']===strlen($app['slug']),'shared/private attribution');
    }
    $clock=0;
    $slow=new DiskMeasurement($db,$root,null,function () use (&$clock) {return $clock+=3;});
    $partial=$slow->measure();
    checkDisk($partial['timeout'] && $partial['partial'],'deadline');
    foreach (['disk','disk-settings'] as $action) {
        diskFault('session',401,fn()=>(new Owner($db,[],true))->handle($action,[]));
    }
    $settings=$scope+['budget_mb'=>500,'external_mb'=>4,'warn_pct'=>80,'crit_pct'=>95,'version'=>0];
    foreach ([['budget_mb'=>0],['budget_mb'=>1048577],['budget_mb'=>'1'],['external_mb'=>-1],
        ['warn_pct'=>49],['crit_pct'=>80],['crit_pct'=>101]] as $patch) {
        diskFault('invalid_budget',422,fn()=>$projects->handle('disk-settings',$patch+$settings));
    }
    $saved=$projects->handle('disk-settings',$settings);
    checkDisk($saved['settings']['version']===1 && $db->one("SELECT count(*) n FROM audit WHERE action='disk-settings'")['n']===1,'audited');
    diskFault('stale',409,fn()=>$projects->handle('disk-settings',$settings));
    $db->query("INSERT INTO disk_history VALUES('2000-01-01',1)");
    $result=$projects->handle('disk',$scope);
    checkDisk($result['total_bytes']===$result['local_bytes']+4*1048576 && count($result['history'])===1 &&
        $result['history'][0]['bytes']===$result['total_bytes'],'history');
    $json=json_encode($result,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    foreach ([$root,'sensitive.txt',$pid,'private','control.sqlite'] as $value) checkDisk(!str_contains($json,$value),'redaction');
    file_put_contents($root.'another.log','more');
    checkDisk($result===$usage->read(['refresh'=>true]),'refresh cooldown');
    $db->query('UPDATE disk_cache SET measured_at=0');
    $lock=fopen($root.'disk.lock','c');
    flock($lock,LOCK_EX);
    diskFault('disk_busy',503,fn()=>$usage->read(['refresh'=>true]));
    fclose($lock);
    checkDisk($usage->read(['cached_only'=>true])['total_bytes']===$result['total_bytes'],'cached overview');
    checkDisk($usage->read(['refresh'=>true])['local_bytes']>$result['local_bytes'],'refresh');
    echo "Disk totals, isolation, timeout, validation, auth, history, cache and lock passed\n";
} finally {
    foreach (glob($root.'*') as $path) unlink($path);
    rmdir($root);
}
