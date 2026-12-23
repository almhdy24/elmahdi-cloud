<?php
declare(strict_types=1);
// Interop test only (never deployed, never in a zip). Builds a throwaway copy of the API tree with a temporary database:
// project waraqatak / env prod, apps `waraqatak` (Android) and `waraqatak-windows` (Windows) as in the real apps, sync.use keys,
// trials, the three switches on, and the owner's sync link waraqatak-windows -> waraqatak. Writes <dir>/config.json for the Dart
// driver, which then starts `php -S` with test/interop/router.php. Only 127.0.0.1 is ever used.
//
//   php test/interop/setup.php <empty dir>
use App\Cloud\{Control,Passwords,Projects};
if (PHP_SAPI!=='cli') exit(1);
require __DIR__.'/../../api.almhdy24.com/vendor/autoload.php';
umask(0077);
$dir=rtrim($argv[1] ?? '','/');
if ($dir==='' || !is_dir($dir) || count(scandir($dir))>2) { fwrite(STDERR,"usage: setup.php <empty dir>\n"); exit(2); }
$api=realpath(__DIR__.'/../../api.almhdy24.com');
$tree=$dir.'/api';
$copy=function (string $from,string $to) use (&$copy) {
    mkdir($to,0700,true);
    foreach (scandir($from) as $f) {
        if ($f==='.' || $f==='..' || in_array($f,['vendor','writable','.git','.env'],true)) continue;
        is_dir("$from/$f") ? $copy("$from/$f","$to/$f") : copy("$from/$f","$to/$f");
    }
};
$copy($api,$tree);
symlink($api.'/vendor',$tree.'/vendor');
foreach (['cache','logs','session','uploads','cloud'] as $d) mkdir("$tree/writable/$d",0700,true);
$sock=stream_socket_server('tcp://127.0.0.1:0');
$port=(int)explode(':',stream_socket_get_name($sock,false))[1];
fclose($sock);
file_put_contents("$tree/.env","CI_ENVIRONMENT = production\napp.baseURL = 'http://127.0.0.1:$port/'\napp.forceGlobalSecureRequests = false\napp.appTimezone = 'UTC'\nlogger.threshold = 4\n");
$root="$tree/writable/cloud/";
$sign=bin2hex(random_bytes(32));
file_put_contents($root.'owner.php',"<?php\nreturn ".var_export(['hash'=>Passwords::hash('pw-'.bin2hex(random_bytes(8))),'secret'=>'JBSWY3DPEHPK3PXP','sign'=>$sign],true).";\n");
$control=Control::init($root.'control.sqlite');
$projects=new Projects($control,$root,$sign);
$projects->handle('create',['project'=>'waraqatak','env'=>'prod','name'=>'Waraqatak']);
$base=fn()=>['project'=>'waraqatak','env'=>'prod','version'=>$projects->find('waraqatak','prod')['version']];
$projects->handle('settings',$base()+['name'=>'Waraqatak','enabled'=>true,'quota'=>20,'services'=>['config','licenses']]);
$appIn=['edit'=>false,'origin'=>'','enabled'=>true,'daily'=>100000,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false,'local_mb'=>0];
$scopes=['config.read','licenses.use','sync.use'];
$keys=[];
foreach (['waraqatak'=>'android','waraqatak-windows'=>'windows','other'=>'android'] as $slug=>$platform) {
    $keys[$slug]=$projects->handle('application',$base()+$appIn+['app'=>$slug,'name'=>$slug,'platform'=>$platform,'client'=>$platform==='android' ? 'test.interop.'.str_replace('-','_',$slug) : $slug,'scopes'=>$scopes])['secret'];
    $projects->handle('trial-settings',$base()+['app'=>$slug,'enabled'=>true,'days'=>7,'features'=>['sync']]);
}
$projects->handle('sync-switches',$base()+['app'=>'waraqatak','sync_enabled'=>true,'sync_relay_enabled'=>true,'sync_min_protocol'=>1]);
$projects->handle('sync-link',$base()+['app'=>'waraqatak-windows','host'=>'waraqatak']);
file_put_contents($dir.'/config.json',json_encode([
    'port'=>$port,'tree'=>$tree,'root'=>$root,
    'base'=>"/api/v1/projects/waraqatak/envs/prod/apps/",
    'keys'=>$keys,
],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
echo "ready on 127.0.0.1:$port\n";
