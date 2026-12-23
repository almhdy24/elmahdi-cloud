<?php
declare(strict_types=1);
use App\Cloud\{Control,Store,Fault,Projects,StorageBudget,Data};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function refused(callable $f,string $code=''):bool { try { $f(); return false; } catch (Fault $e) { return $code==='' || $e->getMessage()===$code; } }
const MIB=1048576;
$S=fn(array $o=[])=>$o+['enabled'=>true,'quota_mb'=>2048,'reserve_mb'=>200,'share_pct'=>67,'margin_mb'=>100,'version'=>0];
$M=fn(array $o=[])=>$o+['at'=>time(),'partial'=>false,'files'=>10*MIB,'database'=>5*MIB,'backups'=>0,'other'=>5*MIB,'total'=>20*MIB];

// ---- 1. the calculation, no I/O ------------------------------------------------------------------------------------------------
$c=StorageBudget::calc($S(['enabled'=>false]),2048,0,null,0);
verify($c['reason']==='legacy' && $c['app_max_mb']===20 && $c['env_quota_max_mb']===20,'off: today\'s 20 MiB');
$c=StorageBudget::calc($S(['quota_mb'=>null]),null,0,$M(),0);
verify($c['reason']==='no_quota' && $c['app_max_mb']===20,'no quota entered: stays at 20');
$c=StorageBudget::calc($S(['reserve_mb'=>null]),2048,0,null,0);
verify($c['reason']==='no_measurement' && $c['app_max_mb']===20,'no reserve known: stays at 20');
$c=StorageBudget::calc($S(),null,0,null,0);
verify($c['reason']==='budget' && $c['pool_mb']===1238 && $c['app_max_mb']===1238 && $c['env_quota_max_mb']===1238,'2048 MiB quota, 200 reserved, 67 %: pool 1238 = floor(1848*0.67)');
verify(StorageBudget::calc($S(),null,0,null,100)['app_max_mb']===1138,'100 MiB already granted to others');
verify(StorageBudget::calc($S(),null,0,null,100,100)['app_max_mb']===1238,'an app\'s own limit does not count against itself');
verify(StorageBudget::calc($S(),null,0,null,5000)['app_max_mb']===0,'granted beyond the pool: nothing more, never negative');
verify(StorageBudget::calc($S(),null,0,null,1238)['app_max_mb']===0 && StorageBudget::calc($S(),null,0,null,1237)['app_max_mb']===1,'boundary at the pool');
verify(StorageBudget::calc($S(['share_pct'=>50]),null,0,null,0)['pool_mb']===924,'share changed to 50 %');
verify(StorageBudget::calc($S(['share_pct'=>90]),null,0,null,0)['pool_mb']===1663,'share changed to 90 %');
verify(StorageBudget::calc($S(['quota_mb'=>1024]),null,0,null,0)['pool_mb']===552,'quota changed to 1 GiB');
verify(StorageBudget::calc($S(['quota_mb'=>null]),2048,0,null,0)['pool_mb']===1238,'quota falls back to the Usage and disk number');
verify(StorageBudget::calc($S(['quota_mb'=>200]),null,0,null,0)['pool_mb']===0,'quota not above the reserve: pool 0');
// Automatic reserve: everything that is not an app file, backups assumed to reach 4 copies of the data, plus 10 %, plus external usage.
$c=StorageBudget::calc($S(['reserve_mb'=>null]),2048,50,$M(),0);
verify($c['reserve_auto_mb']===(int)ceil((5+5+60)*1.10)+50 && $c['reserve_mb']===$c['reserve_auto_mb'],'auto reserve counts 4 backup copies of the data, database, other, 10 % and external');
verify($c['backups_worst_mb']===60,'worst-case backups shown');
$big=StorageBudget::calc($S(['reserve_mb'=>null]),2048,0,$M(['backups'=>300*MIB]),0);
verify($big['reserve_auto_mb']===(int)ceil((5+5+300)*1.10),'existing backups larger than 4 copies are counted as they are');
verify(StorageBudget::calc($S(['reserve_mb'=>500]),2048,0,$M(),0)['reserve_mb']===500 && StorageBudget::calc($S(['reserve_mb'=>10]),2048,0,$M(),0)['reserve_mb']===77,'reserve = the larger of the owner\'s number and the automatic one');

// ---- 2. a real environment ---------------------------------------------------------------------------------------------------------
$root=sys_get_temp_dir().'/sb'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$control=Control::init($root.'control');
$projects=new Projects($control,$root,str_repeat('k',64));
$projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
$p=$projects->find('shop','prod');
$app=fn(string $slug,array $more=[])=>$more+['edit'=>false,'name'=>$slug,'platform'=>'android','client'=>'com.example.'.$slug,'origin'=>'','enabled'=>true,'scopes'=>['config.read','files.read','files.write'],
    'daily'=>100,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false,'allowed_backends'=>['local'],'default_storage'=>'local','local_mb'=>5];
$save=function (string $slug,array $more=[]) use ($projects,$control) { $v=$projects->find('shop','prod')['version']; $more['edit']=(bool)$control->one('SELECT 1 x FROM apps WHERE slug=?',[$slug]); return $projects->handle('application',['project'=>'shop','env'=>'prod','version'=>$v,'app'=>$slug]+$GLOBALS['app']($slug,$more)); };
$settings=fn(int $quota)=>$projects->handle('settings',['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version'],'name'=>'Shop','enabled'=>true,'quota'=>$quota,'services'=>['config','auth','database','storage']]);
$budget=new StorageBudget($control,$root);
$pid=$p['id'];
$limit=fn(string $slug)=>$projects->platform()->app($pid,$slug,false)['local_mb'];

// Budget off (default): the old rules, byte for byte.
$save('alpha',['local_mb'=>20]);
verify($limit('alpha')===20 && $budget->appMax($pid,'alpha')===20,'20 MiB is accepted');
verify(refused(fn()=>$save('alpha',['local_mb'=>21]),'invalid_limit'),'21 MiB is refused with the old code while the budget is off');
verify(refused(fn()=>$settings(21)),'an environment quota of 21 is refused while the budget is off');
$settings(20);
// On MySQL the table comes from the imported schema; on SQLite it is created only when the budget is turned on.
verify($limit('alpha')===20 && (App\Cloud\Control::configured()!==null || !$control->has('table','app_local_limit')),'no new table is needed or created until the owner enables the budget');
verify($budget->summary($pid)['new_app_max_mb']===20 && $budget->summary($pid)['figures']['reason']==='legacy','summary says legacy');

// The owner turns it on. Measurement numbers come from the Usage and disk cache.
$control->query('CREATE TABLE IF NOT EXISTS disk_cache(id INTEGER PRIMARY KEY CHECK(id=1),measured_at INTEGER NOT NULL,snapshot TEXT NOT NULL)');
$snap=fn(int $files,int $db,int $backups,int $other)=>json_encode(['measured_at'=>time(),'partial'=>false,'local_bytes'=>$files+$db+$backups+$other,'categories'=>[['key'=>'files','bytes'=>$files],['key'=>'database','bytes'=>$db],['key'=>'backups','bytes'=>$backups],['key'=>'mail','bytes'=>0],['key'=>'analytics','bytes'=>0],['key'=>'logs','bytes'=>$other],['key'=>'system','bytes'=>0]]]);
$control->query('INSERT OR REPLACE INTO disk_cache VALUES(1,?,?)',[time(),$snap(10*MIB,5*MIB,0,5*MIB)]);
$bad=[['enabled'=>'yes'],['quota_mb'=>0],['quota_mb'=>2000000],['share_pct'=>5],['share_pct'=>95],['margin_mb'=>-1],['reserve_mb'=>9999999],['unknown'=>1]];
foreach ($bad as $b) verify(refused(fn()=>$budget->save($pid,$b+['version'=>0,'enabled'=>true,'quota_mb'=>2048,'reserve_mb'=>200,'share_pct'=>67,'margin_mb'=>100])),'bad budget value '.json_encode($b));
verify(refused(fn()=>$budget->save($pid,['version'=>0,'enabled'=>true,'quota_mb'=>null,'reserve_mb'=>200,'share_pct'=>67,'margin_mb'=>100]),'quota_required'),'enabled with no quota anywhere is refused');
verify(refused(fn()=>$budget->save($pid,['version'=>5,'enabled'=>true,'quota_mb'=>2048,'reserve_mb'=>200,'share_pct'=>67,'margin_mb'=>100]),'stale'),'stale version');
$sum=$projects->handle('storage-budget-settings',['project'=>'shop','env'=>'prod','version'=>0,'enabled'=>true,'quota_mb'=>2048,'reserve_mb'=>200,'share_pct'=>67,'margin_mb'=>100]);
verify($sum['figures']['pool_mb']===1238 && $sum['settings']['version']===1 && $sum['apps']['alpha']===1238 && $sum['figures']['granted_mb']===20,'summary after enabling: pool 1238, alpha holds 20, its own limit does not count against itself');
verify($control->one("SELECT count(*) n FROM audit WHERE action='storage-budget-settings'")['n']===1,'the change is audited');
verify($limit('alpha')===20,'an existing limit is untouched');
// Raising a limit above 20: computed maximum, enforced on the server whatever the UI sends.
verify($budget->appMax($pid,'alpha')===1238,'alpha may now go up to the whole pool (it is the only app)');
$save('alpha',['local_mb'=>1000]);
verify($limit('alpha')===1000 && (int)$control->one('SELECT local_mb n FROM app_storage WHERE app=?',['alpha'])['n']===20 && (int)$control->one('SELECT mb n FROM app_local_limit WHERE app=?',['alpha'])['n']===1000,'above 20: app_storage keeps 20, the large-limit table keeps 1000');
verify(refused(fn()=>$save('alpha',['local_mb'=>1239]),'budget_max'),'one MiB above the maximum is refused');
verify(refused(fn()=>$save('alpha',['local_mb'=>999999]),'budget_max'),'a huge value sent by a tampered UI is refused');
verify(refused(fn()=>$save('alpha',['local_mb'=>-1]),'invalid_limit') && refused(fn()=>$save('alpha',['local_mb'=>'1000']),'invalid_limit'),'negative and non-integer values are refused');
// Several apps share the pool.
$save('beta',['local_mb'=>5,'client'=>'com.example.beta']);
verify($budget->appMax($pid,'beta')===238 && $budget->appMax($pid,'alpha')===1238-5,'beta may use what alpha left; alpha may use what beta left');
verify(refused(fn()=>$save('beta',['local_mb'=>239,'client'=>'com.example.beta']),'budget_max'),'beta cannot take more than the rest of the pool');
$save('beta',['local_mb'=>238,'client'=>'com.example.beta']);
verify($budget->appMax($pid,'beta')===238 && $budget->summary($pid)['new_app_max_mb']===0,'pool fully granted: a new app gets 0');
verify(refused(fn()=>$save('gamma',['local_mb'=>1,'client'=>'com.example.gamma']),'budget_max'),'a third app cannot be granted anything');
// Shrinking the budget never touches stored limits; keeping or lowering is still allowed, raising is not.
$budget->save($pid,['version'=>1,'enabled'=>true,'quota_mb'=>1024,'reserve_mb'=>200,'share_pct'=>67,'margin_mb'=>100]);
verify($limit('alpha')===1000 && $limit('beta')===238,'limits unchanged after the quota fell');
$f=$budget->summary($pid);
verify($f['figures']['pool_mb']===552 && in_array('over_budget',$f['warnings'],true),'over budget is reported');
$save('alpha',['local_mb'=>1000]);
verify(refused(fn()=>$save('alpha',['local_mb'=>1001]),'budget_max'),'raising above the current value is refused');
$save('alpha',['local_mb'=>300]);
verify($limit('alpha')===300 && (int)$control->one('SELECT mb n FROM app_local_limit WHERE app=?',['alpha'])['n']===300,'lowering is allowed');
$save('alpha',['local_mb'=>15]);
verify($limit('alpha')===15 && !$control->one('SELECT 1 x FROM app_local_limit WHERE app=?',['alpha']),'back to 20 or less: the large-limit row is removed');
// Environment quota: same computed maximum, an unchanged value is always accepted.
$budget->save($pid,['version'=>2,'enabled'=>true,'quota_mb'=>2048,'reserve_mb'=>200,'share_pct'=>67,'margin_mb'=>100]);
$settings(1238);
verify($projects->find('shop','prod')['quota']===1238 && refused(fn()=>$settings(1239)),'environment quota up to the pool, not beyond');
$budget->save($pid,['version'=>3,'enabled'=>true,'quota_mb'=>1024,'reserve_mb'=>200,'share_pct'=>67,'margin_mb'=>100]);
$settings(1238);
verify($projects->find('shop','prod')['quota']===1238,'an unchanged quota can be saved after the pool shrank');
$settings(300);
// The reserve can come from the measurement alone, and backups are counted in it.
$budget->save($pid,['version'=>4,'enabled'=>true,'quota_mb'=>2048,'reserve_mb'=>null,'share_pct'=>67,'margin_mb'=>100]);
$a=$budget->summary($pid)['figures'];
verify($a['reserve_auto_mb']===(int)ceil((5+5+60)*1.10) && $a['pool_mb']===(int)floor((2048-77)*0.67),'reserve computed from the measurement');
$control->query('INSERT OR REPLACE INTO disk_cache VALUES(1,?,?)',[time(),$snap(10*MIB,5*MIB,400*MIB,5*MIB)]);
$b=$budget->summary($pid)['figures'];
verify($b['reserve_mb']>$a['reserve_mb'] && $b['pool_mb']<$a['pool_mb'],'big backups shrink the pool');
$control->query('INSERT OR REPLACE INTO disk_cache VALUES(1,?,?)',[time()-9*86400,$snap(10*MIB,5*MIB,0,5*MIB)]);
verify(in_array('stale_measurement',$budget->summary($pid)['warnings'],true),'old measurement is reported');
// Dropping the new tables returns every app to the stored 20 MiB, the documented rollback.
// SQLite only: the code cannot create these tables on MySQL (they come from the migration), so it cannot re-install them here.
if (App\Cloud\Control::configured()===null) {
    $control->query('DROP TABLE app_local_limit');$control->query('DROP TABLE storage_budget');
    verify($limit('alpha')===15 && $budget->appMax($pid,'alpha')===20 && !$budget->settings()['enabled'],'rollback: tables gone, old behavior');
    verify(refused(fn()=>$save('alpha',['local_mb'=>21]),'invalid_limit'),'rollback: 21 refused again');
    StorageBudget::install($control);
}

// ---- 3. uploads: limits above 20 MiB, the data-store ceiling, the safety margin ------------------------------------------------------
$budget->save($pid,['version'=>$budget->settings()['version'],'enabled'=>true,'quota_mb'=>2048,'reserve_mb'=>200,'share_pct'=>67,'margin_mb'=>100]);
$settings(100);
$save('alpha',['local_mb'=>45]);
StorageBudget::apply($control);
verify(StorageBudget::$marginBytes===100*MIB && Store::$maxBytes===(1238+40)*MIB,'apply: margin on, data-store ceiling = pool + 40 MiB');
$store=$projects->storeFor($projects->find('shop','prod'),null,'data');
$alpha=$projects->platform()->app($pid,'alpha');
StorageBudget::$freeProbe=fn()=>10*1024*MIB;
$blob=str_repeat('x',5*MIB);
for ($i=0;$i<9;$i++) Data::put($store,'u1','f'.$i,'','application/octet-stream',$blob,100,$alpha);
clearstatcache();   // PHP 8.3 may keep the size seen before the writes (C16)
$size=filesize($store->path);
verify($size>40*MIB,'a data store grew past the old 40 MiB ceiling ('.round($size/MIB).' MiB)');
verify(refused(fn()=>Data::put($store,'u1','x','','application/octet-stream',$blob,100,$alpha),'quota'),'the 46th MiB is refused by the app limit (45)');
$capped=function () use ($projects,$pid) { Store::$maxBytes=null; $s=$projects->storeFor($projects->find('shop','prod'),null,'data'); try { Data::put($s,'u2','y','','application/octet-stream',str_repeat('y',2*MIB),100,null); return 'accepted'; } catch (\Throwable $e) { return 'refused'; } };
verify($capped()==='refused','without the budget the old 40 MiB data-store ceiling still applies to a bigger store');
StorageBudget::apply($control);
// Safety margin: free space under the margin refuses the upload with its own code.
StorageBudget::$freeProbe=fn()=>(100*MIB)+1;
verify(refused(fn()=>Data::put($store,'u3','z','','text/plain',str_repeat('z',2),100,null),'disk_low'),'free space minus the file under the margin: refused');
StorageBudget::$freeProbe=fn()=>(100*MIB)+10;
Data::put($store,'u3','z','','text/plain','zz',100,null);
verify(true,'exactly at the margin is allowed');
$sum=$budget->summary($pid);StorageBudget::$freeProbe=fn()=>50*MIB;
verify(in_array('free_low',$budget->summary($pid)['warnings'],true) && $budget->summary($pid)['free_mb']===50,'a free-space warning appears under the margin');
StorageBudget::$freeProbe=null;
$budget->save($pid,['version'=>$budget->settings()['version'],'enabled'=>false,'quota_mb'=>2048,'reserve_mb'=>200,'share_pct'=>67,'margin_mb'=>100]);
StorageBudget::apply($control);
verify(StorageBudget::$marginBytes===0 && Store::$maxBytes===null,'turning the budget off removes the margin and the larger ceiling');

// ---- 4. concurrent uploads cannot overshoot ----------------------------------------------------------------------------------------
$croot=sys_get_temp_dir().'/sbc'.bin2hex(random_bytes(4)).'/';mkdir($croot,0700);
$cs=Store::init($croot.'c.sqlite','project');
$worker='require "'.__DIR__.'/../api.almhdy24.com/vendor/autoload.php"; $s=new App\Cloud\Store("'.$croot.'c.sqlite"); $app=["share_data"=>0,"local_mb"=>20,"slug"=>"a"];'
    .'try { App\Cloud\Data::put($s,"u","n","","application/octet-stream",str_repeat("x",4*1048576),20,$app); echo "ok"; } catch (App\Cloud\Fault $e) { echo $e->getMessage(); }';
$procs=[];
for ($i=0;$i<8;$i++) $procs[]=proc_open(['php','-r',$worker],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i]);
$ok=0;$quota=0;
foreach ($procs as $i=>$pr) { $out=stream_get_contents($pipes[$i][1]); proc_close($pr); if ($out==='ok') $ok++; elseif ($out==='quota') $quota++; }
$total=(int)$cs->one('SELECT coalesce(sum(bytes),0) n FROM files')['n'];
verify($ok===5 && $quota===3 && $total===20*MIB,"8 parallel 4 MiB uploads into a 20 MiB limit: $ok accepted, $quota refused, $total bytes stored");
echo "PASS storage budget: calculation and boundaries, several apps, ratio and quota changes, backups counted, server-side maximum, rollback, margin, store ceiling, concurrency\n";
