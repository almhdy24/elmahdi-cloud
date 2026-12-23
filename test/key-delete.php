<?php
declare(strict_types=1);
// Delete an API key: only a revoked (archived) key can be deleted; its rows and label go, the audit keeps a line, and an
// app restore after the key was deleted still works.
use App\Cloud\{Control,Fault,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function code(callable $f):string { try { $f(); return 'ok'; } catch (Fault $e) { return $e->getMessage(); } }
$root=sys_get_temp_dir().'/kdel'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
try {
    $control=Control::init($root.'control');
    $projects=new Projects($control,$root,str_repeat('s',64));
    $projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
    $v=fn()=>['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version']];
    $projects->handle('application',$v()+['app'=>'demo','edit'=>false,'name'=>'Demo','platform'=>'android','client'=>'com.x.demo','origin'=>'','enabled'=>true,
        'scopes'=>['config.read'],'daily'=>100,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false]);
    $projects->handle('issue',$v()+['app'=>'demo','kind'=>'public','scopes'=>['config.read'],'label'=>'Old test key']);
    $kid=$control->one('SELECT id FROM keys ORDER BY created DESC,id DESC LIMIT 1')['id'];
    verify(code(fn()=>$projects->handle('key-delete',$v()+['key_id'=>$kid]))==='key_active','an active key must be revoked first');
    verify(code(fn()=>$projects->handle('key-delete',$v()+['key_id'=>'nope']))==='unknown_key','unknown key');
    $projects->handle('revoke',$v()+['key_id'=>$kid]);
    $projects->handle('key-delete',$v()+['key_id'=>$kid]);
    verify(!$control->one('SELECT 1 FROM keys WHERE id=?',[$kid]) && !$control->one('SELECT 1 FROM app_keys WHERE kid=?',[$kid]) && !$control->one('SELECT 1 FROM key_meta WHERE kid=?',[$kid]),'key, binding and label removed');
    verify(!in_array($kid,array_column($projects->handle('view',['project'=>'shop','env'=>'prod','section'=>'keys'])['keys'],'id'),true),'gone from the key list');
    verify((int)$control->one("SELECT count(*) n FROM audit WHERE action=?",['key-delete:'.$kid])['n']===1,'audited with the key id');
    // Archive revokes the app's keys; deleting one of them, then restoring the app, still works and brings back the others.
    $projects->handle('issue',$v()+['app'=>'demo','kind'=>'public','scopes'=>['config.read']]);
    $keys=array_column($control->rows('SELECT k.id FROM keys k JOIN app_keys a ON a.kid=k.id WHERE a.app=? AND k.revoked IS NULL',['demo']),'id');
    verify(count($keys)===2,'two active keys before archive');
    $projects->handle('app-archive',$v()+['app'=>'demo']);
    $projects->handle('key-delete',$v()+['key_id'=>$keys[0]]);
    $projects->handle('app-restore',$v()+['app'=>'demo']);
    verify($control->one('SELECT revoked FROM keys WHERE id=?',[$keys[1]])['revoked']===null && !$control->one('SELECT 1 FROM keys WHERE id=?',[$keys[0]]),'restore brings back the other key; the deleted one stays deleted');
    verify(str_contains(file_get_contents(__DIR__.'/../api.almhdy24.com/app/Cloud/Owner.php'),"'key-delete'"),'needs the owner password');
    echo "PASS key delete: revoked keys only, rows and label removed, audited, archive restore still works\n";
} finally {
    foreach (glob($root.'*') as $f) unlink($f);
    rmdir($root);
}
