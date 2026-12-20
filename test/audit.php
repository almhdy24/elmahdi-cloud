<?php
declare(strict_types=1);
// Regression tests for docs/AUDIT-API.md. One section per finding. Runs on SQLite, or on MariaDB/MySQL when database.default.* is set.
use App\Cloud\{Control,Store,Fault,Meter,Projects,MysqlStore,Identity,Flags};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function denied(callable $f,string $code):bool { try { $f(); return false; } catch (Fault $e) { return $e->getMessage()===$code; } }
$root=sys_get_temp_dir().'/aud'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$control=Control::init($root.'control');
$projects=new Projects($control,$root,str_repeat('s',64));
$projects->handle('create',['project'=>'au','env'=>'prod','name'=>'Audit']);
$version=fn()=>$projects->find('au','prod')['version'];
$app=function (string $slug,array $over=[]) use ($projects,$version) {
    $projects->handle('application',$over+['project'=>'au','env'=>'prod','version'=>$version(),'app'=>$slug,'edit'=>false,'name'=>$slug,'platform'=>'server','client'=>$slug,'origin'=>'',
        'enabled'=>true,'scopes'=>['config.read'],'daily'=>100,'storage_mb'=>1,'ai_daily'=>5,'ai_budget'=>1000,'mail_daily'=>5,'share_auth'=>false,'share_data'=>false]);
    return $projects->platform()->app($projects->find('au','prod')['id'],$slug);
};

// A1. MySQL 8 has no CAST(x AS INTEGER); the translation must use SIGNED. SQLite and MariaDB accept both.
verify(str_contains(MysqlStore::translate('SELECT 1 FROM sessions WHERE seen+idle>CAST(? AS INTEGER)'),'AS SIGNED'),'A1 cast');
verify(!str_contains(MysqlStore::translate('SELECT CAST(? AS INTEGER) n'),'INTEGER'),'A1 cast 2');

// A2. Invalid UTF-8 never enters a stored text (a file name from a native client would make every later listing fail to encode).
verify(denied(fn()=>Fault::text("bad\xff.png",140),'invalid_input'),'A2 invalid utf8');
verify(Fault::text('ملف.png',140)==='ملف.png','A2 arabic accepted');

echo "PASS audit regressions\n";
