<?php
declare(strict_types=1);
use App\Cloud\{Control,Fault,Licensing,Store};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
umask(0077);
if (PHP_SAPI!=='cli') exit;
function ensure(bool $test):void {
    if (!$test) throw new RuntimeException('License invariant failed');
}
if (($argv[1] ?? '')==='worker') {
    [$dir,$k,$code,$t]=json_decode(stream_get_contents(STDIN),true);
    $db=Control::configured() ? Control::open($dir.'/') : new Store($dir.'/control.sqlite');
    $service=new Licensing($db,['id'=>'a'],$k);
    while (microtime(true)<$t) usleep(1000);
    try {
        $result=$service->redeem(['code'=>$code],null,bin2hex(random_bytes(32)),'');
        exit($result['active']?0:2);
    } catch (Fault $e) {
        exit($e->getMessage()==='invalid_invite'?1:3);
    }
}
$dir=__DIR__.'/race-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
    $db=Control::init($dir.'/control.sqlite');
    $app=Store::init($dir.'/users.sqlite','project');
    $db->atomic(fn()=>Licensing::install($db));
    $db->query("INSERT INTO projects(id,project,env,name) VALUES('a','demo','dev','Demo'),('b','demo','prod','Demo')");
    $k=bin2hex(random_bytes(32));
    $service=new Licensing($db,['id'=>'a','services'=>['licenses','auth']],$k);
    $other=new Licensing($db,['id'=>'b','services'=>['licenses']],$k);
    $grant=$db->atomic(fn()=>$service->manage(['op'=>'issue','mode'=>'device','label'=>'Race','features'=>['one'],'seats'=>2,'days'=>1],$app));
    $t=microtime(true)+0.5;
    $workers=[];
    for ($i=0;$i<2;$i++) {
        $workers[]=proc_open([PHP_BINARY,__FILE__,'worker'],[0=>['pipe','r']],$pipes);
        fwrite($pipes[0],json_encode([$dir,$k,$grant['secret'],$t]));
        fclose($pipes[0]);
    }
    $codes=array_map('proc_close',$workers);
    sort($codes);
    ensure($codes===[0,1] && $db->one('SELECT count(*) n FROM installations')['n']===1);
    $id=$grant['id'];
    $new=$db->atomic(fn()=>$service->manage(['op'=>'invite','id'=>$id],$app));
    $key=bin2hex(random_bytes(32));
    try {
        $other->redeem(['code'=>$new['secret']],null,$key,'');
        ensure(false);
    } catch (Fault $e) { ensure($e->getCode()===403); }
    $service->redeem(['code'=>$new['secret']],null,$key,'');
    ensure($service->access(null,$key,'')['active'] && !$other->access(null,$key,'')['active']);
    $db->query('UPDATE licenses SET expires=? WHERE id=?',[time()-1,$id]);
    ensure(!$service->access(null,$key,'')['active']);
    $db->atomic(fn()=>$service->manage(['op'=>'extend','id'=>$id,'days'=>30],$app));
    ensure($service->access(null,$key,'')['active']);
    echo "PASS simultaneous redeem, environment isolation, expiry and extension\n";
} finally {
    foreach (glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
}
