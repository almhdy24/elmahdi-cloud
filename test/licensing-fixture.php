<?php
declare(strict_types=1);
// Shared setup for test/trial.php and test/licenses-admin.php. Runs on SQLite, or on MariaDB when database.default.* is set.
use App\Cloud\{Control,Store,Fault,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function refused(callable $f,string $code,?int $status=null):bool {
    try { $f(); return false; } catch (Fault $e) { return $e->getMessage()===$code && ($status===null || $e->getCode()===$status); }
}
function hex(): string { return bin2hex(random_bytes(32)); }

/** A project with auth and licenses, one app with a public key and a server key (licenses.manage), and two users. */
function fixture(): array
{
    $root=sys_get_temp_dir().'/lic'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
    $control=Control::init($root.'control');
    $projects=new Projects($control,$root,str_repeat('k',64));
    $projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
    $p=$projects->find('shop','prod');
    $projects->handle('settings',['project'=>'shop','env'=>'prod','version'=>$p['version'],'name'=>'Shop','enabled'=>true,'quota'=>5,'services'=>['config','auth','licenses']]);
    $apps=[];
    $public=null;$server=null;
    foreach (['web','pro'] as $slug) {
        $p=$projects->find('shop','prod');
        $input=['edit'=>false,'name'=>ucfirst($slug),'platform'=>'server','client'=>$slug,'origin'=>'','enabled'=>true,
            'scopes'=>['config.read','auth.start','licenses.use','licenses.manage'],'daily'=>100000,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>true,'share_data'=>true];
        $keys[$slug]['public']=$projects->handle('application',['project'=>'shop','env'=>'prod','version'=>$p['version'],'app'=>$slug]+$input)['secret'];
        $p=$projects->find('shop','prod');
        $keys[$slug]['server']=$projects->handle('issue',['project'=>'shop','env'=>'prod','version'=>$p['version'],'app'=>$slug,'kind'=>'server','scopes'=>['licenses.manage']])['secret'];
        $apps[$slug]=$projects->platform()->app($p['id'],$slug);
    }
    $p=$projects->find('shop','prod');
    $users=$projects->storeFor($p,$apps['web'],'auth');
    $now=time();
    foreach ([['u1','a@example.com','Alice',1,1],['u2','b@example.com','Bob (unverified)',1,0],['u3','c@example.com','Carol (suspended)',0,1]] as [$id,$email,$name,$active,$verified]) {
        $users->query('INSERT INTO users(id,email,name,password,active,created,verified) VALUES(?,?,?,?,?,?,?)',[$id,$email,$name,'x',$active,$now,$verified]);
    }
    return compact('root','control','projects','p','apps','keys','users');
}

function cleanup(array $f): void
{
    foreach (glob($f['root'].'*') as $file) is_file($file) && unlink($file);
    @rmdir($f['root']);
}
