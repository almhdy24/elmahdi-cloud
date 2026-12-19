<?php
declare(strict_types=1);
use App\Cloud\Flags;
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$values=(object)['min_version'=>'2.1.0','maintenance'=>true,'maintenance_message'=>'Back soon','other'=>1];
$g=Flags::gate($values,'2.0.9');
verify($g['update_required'] && $g['maintenance'] && $g['maintenance_message']==='Back soon' && $g['min_version']==='2.1.0','old version is forced');
verify(!Flags::gate($values,'2.1.0')['update_required'] && !Flags::gate($values,'10.0')['update_required'],'equal or newer is fine');
verify(!Flags::gate($values,'')['update_required'],'no version sent never forces');
verify(Flags::gate((object)['min_version'=>'abc','maintenance'=>'yes'],'1.0')===['maintenance'=>false,'maintenance_message'=>'','update_required'=>false,'min_version'=>''],'malformed values are ignored');
// "2.0" and "2.0.0" are the same version; PHP's version_compare says otherwise.
$eq=(object)['min_version'=>'2.0.0'];
verify(!Flags::gate($eq,'2.0')['update_required'] && !Flags::gate($eq,'2.0.0.0')['update_required'] && Flags::gate($eq,'1.9.9.9')['update_required'],'short and long forms of one version');
verify(!Flags::gate((object)['min_version'=>'2.0'],'2.0.0')['update_required'],'long form of a short minimum');
$body=json_encode([['key'=>'beta','type'=>'boolean','default'=>false,'rules'=>[['value'=>true,'min'=>'1.5.0','max'=>'2.0']]]]);
foreach ([['1.5',true],['1.5.0',true],['2.0.0',true],['2',true],['1.4.9',false],['2.0.1',false]] as [$version,$expected]) {
    verify(Flags::resolve('p',$body,['version'=>$version,'platform'=>'android','app'=>'a'])->beta===$expected,'rule range at '.$version);
}
echo "PASS forced update and maintenance gate\n";
