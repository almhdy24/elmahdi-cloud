<?php
declare(strict_types=1);
// C13: Flutter reports versions as 1.6.2+38. config, flags, the update gate and crash reports accept it (the build part is
// dropped on the server); anything else that is not a dotted number is still refused.
use App\Cloud\{Control,Crashes,Fault,Flags};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function code(callable $f):string { try { $f(); return 'ok'; } catch (Fault $e) { return $e->getMessage(); } }
verify(Flags::coreVersion('1.6.2+38')==='1.6.2' && Flags::coreVersion('1.6.2')==='1.6.2' && Flags::coreVersion('2+build.7')==='2','build part dropped');
verify(Flags::coreVersion('v1.6.2')==='v1.6.2' && Flags::coreVersion('1.6.2+')==='1.6.2+','anything else is left for the usual check');
$body=json_encode([['key'=>'min_version','type'=>'string','default'=>'1.6.0']]);
verify(code(fn()=>Flags::resolve('p',$body,['version'=>'1.6.2+38','app'=>'a','platform'=>'android']))==='ok','config accepts 1.6.2+38');
verify(code(fn()=>Flags::resolve('p',$body,['version'=>'v1.6','app'=>'a','platform'=>'android']))==='invalid_version','still refuses v1.6');
$gate=Flags::gate((object)['min_version'=>'1.7.0'],'1.6.2+38');
verify($gate['update_required']===true,'the gate compares the version without the build');
verify(Flags::gate((object)['min_version'=>'1.6.2'],'1.6.2+38')['update_required']===false,'1.6.2+38 meets 1.6.2');
$dir=sys_get_temp_dir().'/bv'.bin2hex(random_bytes(4));mkdir($dir,0700);
try {
    $c=new Crashes(Control::init($dir.'/c.sqlite'));
    $app=['pid'=>'p1','slug'=>'demo','platform'=>'android'];
    verify(code(fn()=>$c->report($app,['message'=>'boom','version'=>'1.6.2+38']))==='ok','crash accepts 1.6.2+38');
    verify($c->report($app,['message'=>'boom','version'=>'1.6.2'])['new']===false,'and folds it with 1.6.2');
    verify(code(fn()=>$c->report($app,['message'=>'boom','version'=>'1.6.2-beta']))==='invalid_version','other suffixes still refused');
} finally { array_map('unlink',glob($dir.'/*'));rmdir($dir); }
echo "PASS build versions: 1.6.2+38 accepted by config, flags, gate and crash; other forms still refused\n";
