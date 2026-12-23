<?php
declare(strict_types=1);
use App\Cloud\{Control,Store,Fault,Projects,Push};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function refused(callable $f,string $code):bool { try { $f(); return false; } catch (Fault $e) { return $e->getMessage()===$code; } }
$root=sys_get_temp_dir().'/life'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$control=Control::init($root.'control');
$projects=new Projects($control,$root,str_repeat('k',64));
$projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
$v=fn()=>$projects->find('shop','prod')['version'];
$base=['project'=>'shop','env'=>'prod'];
$projects->handle('settings',$base+['version'=>$v(),'name'=>'Shop','enabled'=>true,'quota'=>5,'services'=>['config','auth','database','storage']]);
$input=['edit'=>false,'name'=>'Web','platform'=>'android','client'=>'com.example.web','origin'=>'','enabled'=>true,'scopes'=>['config.read','feedback.write','push.register'],
    'daily'=>100,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false];
$keyA=$projects->handle('application',$base+['version'=>$v(),'app'=>'alpha']+$input)['secret'];
$keyB=$projects->handle('application',$base+['version'=>$v(),'app'=>'beta','client'=>'com.example.beta']+$input)['secret'];
$p=$projects->find('shop','prod');
$spare=$projects->handle('issue',$base+['version'=>$v(),'app'=>'alpha','kind'=>'public','scopes'=>['config.read']])['secret'];
$spareId=$control->one('SELECT k.id FROM keys k JOIN app_keys a ON a.kid=k.id WHERE a.app=? ORDER BY k.created DESC,k.id DESC',['alpha']);
$alpha=$projects->platform()->app($p['id'],'alpha');$beta=$projects->platform()->app($p['id'],'beta');
verify($projects->authorize($p,$keyA,'config','config.read',$alpha)==='public','alpha key works before');
// A key the owner revoked earlier must stay revoked after archive and restore.
$revokedBefore=$control->one('SELECT id FROM keys WHERE digest=?',[hash('sha256',"app/alpha\0".$spare)])['id'];
$projects->handle('revoke',$base+['version'=>$v(),'key_id'=>$revokedBefore]);
// Rows that belong to alpha and to beta.
$projects->handle('notify',$base+['version'=>$v(),'app'=>'alpha','title'=>'Hi','body'=>'There','days'=>3]);
$projects->handle('notify',$base+['version'=>$v(),'app'=>'beta','title'=>'Hi','body'=>'There','days'=>3]);
Push::install($control);
foreach (['alpha','beta'] as $slug) $control->query('INSERT INTO push_topics(pid,app,topic,installation,created) VALUES(?,?,?,?,?)',[$p['id'],$slug,'news',str_repeat('a',64),time()]);
$control->query('INSERT INTO usage_daily(pid,app,day,metric,count) VALUES(?,?,?,?,?)',[$p['id'],'alpha',gmdate('Y-m-d'),'requests',5]);
verify(is_file($root.$p['id'].'_alpha.sqlite'),'alpha has a private store');
$n=fn(string $t,string $app)=>(int)$control->one("SELECT count(*) n FROM $t WHERE app=?",[$app])['n'];

// ---- archive ---------------------------------------------------------------------------------------------------
verify(refused(fn()=>$projects->handle('app-archive',$base+['version'=>'stale','app'=>'alpha']),'stale'),'a stale version is refused');
$out=$projects->handle('app-archive',$base+['version'=>$v(),'app'=>'alpha']);
verify($out['state']==='archived' && $out['revoked']===1,'archive revokes the one live key');
verify(refused(fn()=>$projects->platform()->app($p['id'],'alpha'),'app_archived'),'the SDK gets its own code for an archived app');
verify(refused(fn()=>$projects->authorize($p,$keyA,'config','config.read',$alpha),'denied'),'the revoked key is refused');
verify($projects->authorize($p,$keyB,'config','config.read',$beta)==='public','the other app is untouched');
verify(refused(fn()=>$projects->handle('app-archive',$base+['version'=>$v(),'app'=>'alpha']),'app_archived'),'archive twice is refused');
verify(refused(fn()=>$projects->handle('application',$base+['version'=>$v(),'app'=>'alpha','edit'=>true]+array_diff_key($input,['edit'=>1])),'app_archived'),'an archived app cannot be edited back on');
verify(refused(fn()=>$projects->handle('issue',$base+['version'=>$v(),'app'=>'alpha','kind'=>'public','scopes'=>['config.read']]),'app_archived'),'no new key for an archived app');
verify(refused(fn()=>$projects->handle('notify',$base+['version'=>$v(),'app'=>'alpha','title'=>'x','body'=>'y','days'=>1]),'app_archived'),'no message for an archived app');
$view=$projects->handle('view',$base+['section'=>'apps']);
$row=array_values(array_filter($view['apps'],fn($a)=>$a['slug']==='alpha'))[0];
verify(($row['lifecycle']['state'] ?? null)==='archived','the console list shows the state');

// ---- restore ---------------------------------------------------------------------------------------------------
$out=$projects->handle('app-restore',$base+['version'=>$v(),'app'=>'alpha']);
verify($out['state']==='active' && $out['restored_keys']===1,'restore brings back exactly the archived keys');
$alpha=$projects->platform()->app($p['id'],'alpha');
verify($projects->authorize($p,$keyA,'config','config.read',$alpha)==='public','the original key works again');
verify($control->one('SELECT revoked FROM keys WHERE id=?',[$revokedBefore])['revoked']!==null,'a key revoked earlier stays revoked');
verify(refused(fn()=>$projects->handle('app-restore',$base+['version'=>$v(),'app'=>'alpha']),'not_archived'),'restoring a live app is refused');

// ---- delete request and erase ----------------------------------------------------------------------------------
verify(refused(fn()=>$projects->handle('app-delete',$base+['version'=>$v(),'app'=>'alpha','confirm'=>'alpha']),'archive_first'),'an app must be archived before it can be deleted');
$projects->handle('app-archive',$base+['version'=>$v(),'app'=>'alpha']);
verify(refused(fn()=>$projects->handle('app-delete',$base+['version'=>$v(),'app'=>'alpha','confirm'=>'ALPHA']),'confirmation_mismatch'),'the App ID must be typed exactly');
$out=$projects->handle('app-delete',$base+['version'=>$v(),'app'=>'alpha','confirm'=>'alpha']);
verify($out['state']==='pending_delete' && $out['purge_after']>=time()+604000,'a delete request waits the retention period');
verify(refused(fn()=>$projects->handle('app-purge',$base+['version'=>$v(),'app'=>'alpha','confirm'=>'alpha']),'retention_not_over'),'no erase before the retention is over');
$control->query('UPDATE app_lifecycle SET purge_after=? WHERE slug=?',[time()-1,'alpha']);
verify(refused(fn()=>$projects->handle('app-purge',$base+['version'=>$v(),'app'=>'alpha','confirm'=>'beta']),'confirmation_mismatch'),'the erase needs the App ID again');
$control->query('INSERT INTO remote_files(id,pid,app,subject,name,mime,bytes,checksum,state,created) VALUES(?,?,?,?,?,?,?,?,?,?)',['r1',$p['id'],'alpha','s','a.txt','text/plain',1,'c','ready',time()]);
verify(refused(fn()=>$projects->handle('app-purge',$base+['version'=>$v(),'app'=>'alpha','confirm'=>'alpha']),'remote_files_remain'),'provider objects must be removed first');
$control->query('DELETE FROM remote_files WHERE id=?',['r1']);
verify($n('notices','alpha')===1 && $n('push_topics','alpha')===1 && $n('usage_daily','alpha')===1,'alpha rows exist before the erase');
$out=$projects->handle('app-purge',$base+['version'=>$v(),'app'=>'alpha','confirm'=>'alpha']);
verify($out['state']==='erased' && $out['kept_copy']==='deleted-apps/','the erase reports what it did');
verify($control->one('SELECT count(*) n FROM apps WHERE slug=?',['alpha'])['n']===0,'the app row is gone');
foreach (['notices','push_topics','usage_daily','app_keys'] as $t) verify($n($t,'alpha')===0,"no $t row of alpha remains");
verify($control->one('SELECT count(*) n FROM keys WHERE digest=?',[hash('sha256',"app/alpha\0".$keyA)])['n']===0,'its keys are gone');
verify($control->one('SELECT count(*) n FROM app_lifecycle')['n']===0,'the lifecycle row is gone');
verify(!is_file($root.$p['id'].'_alpha.sqlite') && count(glob($root.'deleted-apps/*.sqlite'))===1,'the private store moved to deleted-apps/ (one last copy)');
verify($control->one("SELECT count(*) n FROM audit WHERE action='app-purge:alpha'")['n']===1,'the erase is in the audit log');
verify($control->one("SELECT count(*) n FROM audit WHERE action IN ('app-archive:alpha','app-restore:alpha','app-delete:alpha')")['n']>=4,'every step is in the audit log');
// The other app is complete.
verify($n('notices','beta')===1 && $n('push_topics','beta')===1,'beta rows are untouched');
verify($projects->authorize($p,$keyB,'config','config.read',$projects->platform()->app($p['id'],'beta'))==='public','beta still works');
verify(refused(fn()=>$projects->platform()->app($p['id'],'alpha'),'unknown_app'),'an erased app is unknown');
// A shared-data app: only the files attributed to it go; the shared store and the other app's files stay.
$shared=['share_auth'=>true,'share_data'=>true]+$input;
$projects->handle('application',$base+['version'=>$v(),'app'=>'gamma','client'=>'com.example.gamma']+$shared);
$projects->handle('application',$base+['version'=>$v(),'app'=>'delta','client'=>'com.example.delta']+$shared);
$envStore=new Store($root.$p['id'].'.sqlite');
foreach (['g1'=>'gamma','d1'=>'delta'] as $id=>$slug) {
    $envStore->query('INSERT INTO files VALUES(?,?,?,?,?,?,?,CAST(? AS BLOB),?)',[$id,'u1','a.txt','','text/plain',1,0,'x',time()]);
    \App\Cloud\StoragePolicy::attribute($envStore,$id,$slug);
}
foreach (['app-archive','app-delete'] as $step) $projects->handle($step,$base+['version'=>$v(),'app'=>'gamma','confirm'=>'gamma']);
$control->query('UPDATE app_lifecycle SET purge_after=? WHERE slug=?',[time()-1,'gamma']);
$projects->handle('app-purge',$base+['version'=>$v(),'app'=>'gamma','confirm'=>'gamma']);
verify($envStore->one("SELECT count(*) n FROM files WHERE id='g1'")['n']===0,'a file attributed to the erased shared-data app is gone');
verify($envStore->one("SELECT count(*) n FROM files WHERE id='d1'")['n']===1,'the other shared-data app keeps its file');
verify(is_file($root.$p['id'].'.sqlite'),'the shared store itself is never moved');
unset($envStore);
system('rm -rf '.escapeshellarg($root));
echo "PASS app lifecycle: archive revokes keys and rejects the SDK with app_archived, restore brings back only those keys, delete waits the retention, erase removes every row of the app only, keeps one last copy of private data, audited\n";
