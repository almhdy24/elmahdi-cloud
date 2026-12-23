<?php
declare(strict_types=1);
// D10: every key can carry a label (for example Testing, Official) and shows when it was last used, so a test key is never
// mistaken for the shipped one. last_used is written at most once an hour per key.
use App\Cloud\{Control,Fault,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function refused(callable $f,string $code):bool { try { $f(); return false; } catch (Fault $e) { return $e->getMessage()===$code; } }
$root=sys_get_temp_dir().'/kmeta'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
try {
    $control=Control::init($root.'control');
    $projects=new Projects($control,$root);
    $projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
    $v=fn()=>['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version']];
    $projects->handle('settings',$v()+['name'=>'Shop','enabled'=>true,'quota'=>5,'services'=>['config']]);
    $projects->handle('application',$v()+['app'=>'demo','edit'=>false,'name'=>'Demo','platform'=>'android','client'=>'com.example.demo','origin'=>'','enabled'=>true,
        'scopes'=>['config.read'],'daily'=>100,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false]);
    $test=$projects->handle('issue',$v()+['app'=>'demo','kind'=>'public','scopes'=>['config.read'],'label'=>'Testing'])['secret'];
    $official=$projects->handle('issue',$v()+['app'=>'demo','kind'=>'public','scopes'=>['config.read'],'label'=>'Official 1.6.2'])['secret'];
    $plain=$projects->handle('issue',$v()+['app'=>'demo','kind'=>'public','scopes'=>['config.read']])['secret'];
    $keys=fn()=>array_column($projects->handle('view',['project'=>'shop','env'=>'prod','section'=>'keys'])['keys'],null,'label');
    $k=$keys();
    verify(isset($k['Testing'],$k['Official 1.6.2'],$k['']) && $k['Testing']['last_used']===null && $k['']['label']==='','labels are listed, never used yet');
    // Using a key records when; within the hour it is not written again.
    $p=$projects->find('shop','prod');$app=$projects->platform()->app($p['id'],'demo');
    $projects->authorize($p,$official,'config','config.read',$app);
    $used=$keys()['Official 1.6.2']['last_used'];
    verify(is_int($used) && abs($used-time())<5 && $keys()['Testing']['last_used']===null,'last use recorded for that key only');
    $control->query('UPDATE key_meta SET last_used=? WHERE kid=?',[time()-600,$k['Official 1.6.2']['id']]);
    $projects->authorize($p,$official,'config','config.read',$app);
    verify($keys()['Official 1.6.2']['last_used']===time()-600 || $keys()['Official 1.6.2']['last_used']===time()-601,'not rewritten within the hour');
    $control->query('UPDATE key_meta SET last_used=? WHERE kid=?',[time()-4000,$k['Official 1.6.2']['id']]);
    $projects->authorize($p,$official,'config','config.read',$app);
    verify(abs($keys()['Official 1.6.2']['last_used']-time())<5,'rewritten after an hour');
    $projects->authorize($p,$plain,'config','config.read',$app);
    $all=$projects->handle('view',['project'=>'shop','env'=>'prod','section'=>'keys'])['keys'];
    verify(count(array_filter($all,fn($r)=>$r['label']==='' && is_int($r['last_used'])))===1,'a key issued without a label also records its use');
    // Renaming needs only the session; the label is bounded and may be cleared.
    $projects->handle('key-label',$v()+['key_id'=>$k['Testing']['id'],'label'=>'Testing (emulator)']);
    verify(isset($keys()['Testing (emulator)']),'renamed');
    verify(refused(fn()=>$projects->handle('key-label',$v()+['key_id'=>$k['Testing']['id'],'label'=>str_repeat('x',41)]),'invalid_input'),'label at most 40 characters');
    verify(refused(fn()=>$projects->handle('key-label',$v()+['key_id'=>'nope','label'=>'x']),'unknown_key'),'unknown key');
    // Rotating keeps the label on the new key; the revoked one keeps it too, so the history stays readable.
    $projects->handle('rotate',$v()+['key_id'=>$k['Official 1.6.2']['id']]);
    $rows=array_values(array_filter($projects->handle('view',['project'=>'shop','env'=>'prod','section'=>'keys'])['keys'],fn($r)=>$r['label']==='Official 1.6.2'));
    verify(count($rows)===2 && count(array_filter($rows,fn($r)=>$r['revoked']===null))===1,'rotate keeps the label on the new key');
    // An unlabelled key still authorizes when key_meta is missing (MySQL before the migration is imported).
    $control->query('DROP TABLE key_meta');
    $fresh=new Projects($control,$root);
    verify($fresh->authorize($p,$plain,'config','config.read',$app)==='public','authorize works without key_meta');
    verify(!$control->has('table','key_meta'),'an app request never creates key_meta (the console schema is not changed by app traffic)');
    $fresh->handle('view',['project'=>'shop','env'=>'prod','section'=>'keys']);
    // SQLite creates it on the owner's key list; on MySQL it comes from migrations/2026-12-23-key-meta.mysql.sql.
    verify($control->has('table','key_meta') || App\Cloud\Control::configured()!==null,'the owner key list creates it (SQLite)');
    echo "PASS key labels and last use: listed, recorded hourly, renamed, kept on rotate, optional table\n";
} finally {
    foreach (glob($root.'*') as $f) unlink($f);
    rmdir($root);
}
