<?php
declare(strict_types=1);
use App\Cloud\{Control,Store,Fault,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function refused(callable $f,string $code):bool { try { $f(); return false; } catch (Fault $e) { return $e->getMessage()===$code; } }
$root=sys_get_temp_dir().'/env'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$control=Control::init($root.'control');
$projects=new Projects($control,$root,str_repeat('k',64));
// The first environment, then a second one added to the same project (what the console's "add environment" does).
$projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
$projects->handle('create',['project'=>'shop','env'=>'dev','name'=>'Shop']);
verify(refused(fn()=>$projects->handle('create',['project'=>'shop','env'=>'dev','name'=>'Shop']),'duplicate'),'same pair twice is refused');
$prod=$projects->find('shop','prod');$dev=$projects->find('shop','dev');
verify($prod['id']!==$dev['id'],'each environment has its own id');
foreach (['prod'=>$prod,'dev'=>$dev] as $env=>$p) $projects->handle('settings',['project'=>'shop','env'=>$env,'version'=>$p['version'],'name'=>'Shop','enabled'=>true,'quota'=>5,'services'=>['config','auth','database','storage']]);
$prod=$projects->find('shop','prod');$dev=$projects->find('shop','dev');
$input=['edit'=>false,'name'=>'Web','platform'=>'web','client'=>'web','origin'=>'https://shop.example.com','enabled'=>true,'scopes'=>['config.read','auth.start','documents.read','documents.write'],
    'daily'=>100,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false];
$key=$projects->handle('application',['project'=>'shop','env'=>'prod','version'=>$prod['version'],'app'=>'web']+$input)['secret'];
verify(is_string($key) && str_starts_with($key,'ecp_'),'the application call issues the first public key');
// Apps and keys do not leak into the other environment.
verify($control->one('SELECT count(*) n FROM apps WHERE pid=?',[$dev['id']])['n']===0,'dev starts with no apps');
verify($control->one('SELECT count(*) n FROM keys WHERE pid=?',[$dev['id']])['n']===0,'dev starts with no keys');
$devKey=$projects->handle('application',['project'=>'shop','env'=>'dev','version'=>$dev['version'],'app'=>'web']+$input)['secret'];
$prodApp=$projects->platform()->app($prod['id'],'web');$devApp=$projects->platform()->app($dev['id'],'web');
verify($projects->authorize($prod,$key,'config','config.read',$prodApp)==='public','prod key works in prod');
verify($projects->authorize($dev,$devKey,'config','config.read',$devApp)==='public','dev key works in dev');
verify(refused(fn()=>$projects->authorize($dev,$key,'config','config.read',$devApp),'denied'),'a prod key is refused in dev');
verify(refused(fn()=>$projects->authorize($prod,$devKey,'config','config.read',$prodApp),'denied'),'a dev key is refused in prod');
// Data lives in separate files.
verify($projects->open($prod)->path!==$projects->open($dev)->path && is_file($root.$prod['id'].'.sqlite') && is_file($root.$dev['id'].'.sqlite'),'separate data files');
$db=$projects->database($projects->storeFor($prod,null,'data'),null);
$db->define(['name'=>'notes','schema'=>['title'=>'string']]);
verify(refused(fn()=>$projects->database($projects->storeFor($dev,null,'data'),null)->documents('notes',['op'=>'list']),'unknown_collection'),'a collection made in prod does not exist in dev');
// Pausing one environment leaves the other running.
$projects->handle('settings',['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version'],'name'=>'Shop','enabled'=>false,'quota'=>5,'services'=>['config','auth','database','storage']]);
verify(refused(fn()=>$projects->authorize($projects->find('shop','prod'),$key,'config','config.read',$prodApp),'disabled'),'paused prod refuses its key');
verify($projects->authorize($projects->find('shop','dev'),$devKey,'config','config.read',$devApp)==='public','dev keeps working');
// The environment cap counts every environment of every project.
for ($i=0;$i<10;$i++) $projects->handle('create',['project'=>'extra'.chr(97+$i),'env'=>'prod','name'=>'X']);
verify(refused(fn()=>$projects->handle('create',['project'=>'lastone','env'=>'prod','name'=>'X']),'project_limit'),'the 13th environment is refused');
array_map('unlink',glob($root.'*'));rmdir($root);
echo "PASS environments added to an existing project: separate ids, keys, apps, data files, pause, cap of 12\n";
