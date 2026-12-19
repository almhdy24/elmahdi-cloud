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
echo "PASS forced update and maintenance gate\n";
