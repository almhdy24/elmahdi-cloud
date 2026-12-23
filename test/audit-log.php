<?php
declare(strict_types=1);
// Audit log: rows name their item (key, app, collection, account) and the Activity list can be filtered and paged.
use App\Cloud\{Control,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$root=sys_get_temp_dir().'/aud'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
try {
    $control=Control::init($root.'control');
    $projects=new Projects($control,$root);
    $projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
    $v=fn()=>['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version']];
    $projects->handle('settings',$v()+['name'=>'Shop','enabled'=>true,'quota'=>5,'services'=>['config','database']]);
    $projects->handle('application',$v()+['app'=>'demo','edit'=>false,'name'=>'Demo','platform'=>'android','client'=>'com.x.demo','origin'=>'','enabled'=>true,
        'scopes'=>['config.read'],'daily'=>100,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false]);
    $projects->handle('issue',$v()+['app'=>'demo','kind'=>'public','scopes'=>['config.read']]);
    $kid=$control->one('SELECT id FROM keys ORDER BY created DESC,id DESC LIMIT 1')['id'];
    $projects->handle('revoke',$v()+['key_id'=>$kid]);
    $projects->handle('collection',$v()+['name'=>'notes','schema'=>['title'=>'string'],'indexes'=>[],'unique'=>[]]);
    $actions=array_column($control->rows('SELECT action FROM audit ORDER BY id'),'action');
    verify(in_array('application:demo',$actions,true) && in_array('issue:demo',$actions,true) && in_array('revoke:'.$kid,$actions,true) && in_array('collection:notes',$actions,true),'items named: '.json_encode($actions));
    verify(in_array('settings',$actions,true) && in_array('create',$actions,true),'actions without an item are unchanged');
    // 60 more rows, then filter and page.
    for ($i=0;$i<60;$i++) $projects->handle('draft',$v()+['draft'=>[]]);
    $view=fn(array $extra=[])=>$projects->handle('view',['project'=>'shop','env'=>'prod','section'=>'recovery']+$extra);
    $first=$view();
    verify(count($first['logs'])===40 && $first['logs_more']===true && isset($first['logs'][0]['id']),'first page of 40 with more');
    $second=$view(['audit_before'=>$first['logs'][39]['id']]);
    verify($second['logs'][0]['id']<$first['logs'][39]['id'] && count(array_intersect(array_column($first['logs'],'id'),array_column($second['logs'],'id')))===0,'the next page continues');
    $keys=$view(['audit_q'=>'revoke']);
    verify(count($keys['logs'])===1 && $keys['logs'][0]['action']==='revoke:'.$kid && $keys['logs_more']===false,'filter by text');
    verify(count($view(['audit_q'=>'50%_'])['logs'])===0 && count($view(['audit_q'=>'_'])['logs'])===0 && count($view(['audit_q'=>'!'])['logs'])===0,'LIKE wildcards and the escape character are literal');
    verify(count($view(['audit_q'=>':'])['logs'])===4,'a plain character still matches (the four rows with an item)');
    echo "PASS audit log: item names, filter, paging\n";
} finally {
    foreach (glob($root.'*') as $f) unlink($f);
    rmdir($root);
}
