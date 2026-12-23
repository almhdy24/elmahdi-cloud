<?php
declare(strict_types=1);
// B2: Authentication, Database and Storage at shared scope name the apps whose own store holds that data.
use App\Cloud\{Control,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$root=sys_get_temp_dir().'/sh'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
try {
    $control=Control::init($root.'control');
    $projects=new Projects($control,$root);
    $projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
    $v=fn()=>['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version']];
    $in=['edit'=>false,'platform'=>'android','origin'=>'','enabled'=>true,'scopes'=>['config.read'],'daily'=>100,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_data'=>false];
    $projects->handle('application',$v()+$in+['app'=>'own','name'=>'Own','client'=>'com.x.own','share_auth'=>false]);
    $projects->handle('application',$v()+$in+['app'=>'mixed','name'=>'Mixed','client'=>'com.x.mixed','share_auth'=>true]);
    $projects->handle('application',$v()+$in+['app'=>'empty','name'=>'Empty','client'=>'com.x.empty','share_auth'=>false]);
    $p=$projects->find('shop','prod');
    foreach (['own','mixed'] as $slug) {
        $s=$projects->storeFor($p,$projects->platform()->app($p['id'],$slug),'data');
        $s->query('INSERT INTO users(id,email,name,password,created) VALUES(?,?,?,?,?)',['u-'.$slug,$slug.'@x.test','U','x',time()]);
        $s->query("INSERT INTO collections(name,schema_json) VALUES('notes','{}')");
        $s->query("INSERT INTO documents(id,collection,subject,data,updated) VALUES(?,'notes','u','{}',?)",['d-'.$slug,time()]);
    }
    $view=fn(string $section,array $extra=[])=>$projects->handle('view',['project'=>'shop','env'=>'prod','section'=>$section]+$extra);
    $apps=fn(array $v)=>array_column($v['private_stores'] ?? [],'app');
    verify($apps($view('database'))===['mixed','own'],'database names both apps with documents, not the empty one');
    verify($apps($view('auth'))===['own'],'auth names only the app with its own accounts');
    verify($apps($view('storage'))===[],'storage: no app holds files');
    verify(!isset($view('database',['target'=>'own'])['private_stores']),'not listed once an app is selected');
    $d=$view('database')['private_stores'];
    verify($d[1]['documents']===1 && $d[1]['users']===1,'counts are given');
    echo "PASS scope hints: shared scope names the apps whose own store holds users, documents or files\n";
} finally {
    foreach (glob($root.'*') as $f) unlink($f);
    rmdir($root);
}
