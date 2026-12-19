<?php
// Only bootstrap the standalone local demonstration project.
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
umask(0077);
$local=__DIR__.'/../private/local/';
$root=$local.'cloud/';
if (file_exists($local.'demo-app.key')) exit("Demo already provisioned.\n");
$cloud=new App\Cloud\Projects(new App\Cloud\Store($root.'control.sqlite'),$root);
$id=['project'=>'playground','env'=>'dev'];
$details=['name'=>'مختبر الويب','description'=>'مساحة تجربة محلية مستقلة'];

function update(string $action,array $values):array {
    global $cloud,$id;
    $p=$cloud->find(...array_values($id));
    return $cloud->handle($action,$id+['version'=>$p['version']]+$values);
}
$cloud->handle('create',$id+$details);
update('settings',$details+['enabled'=>true,'quota'=>3,'services'=>['config','database','auth','storage','licenses']]);
update('collection',['name'=>'notes','schema'=>['title'=>'string','done'=>'boolean']]);
update('draft',['draft'=>[
    ['type'=>'boolean','key'=>'show_files','default'=>true,'rules'=>[]],
    ['type'=>'string','key'=>'welcome','default'=>'جرّب التغييرات هنا ثم راجعها في لوحة المالك.'],
    ['type'=>'number','key'=>'page_size','default'=>10],
    ['type'=>'json','key'=>'help','default'=>(object)['topic'=>'notes','language'=>'ar']]
]]);
update('publish',['reason'=>'تجهيز المختبر المحلي']);
$key=update('application',['app'=>'demo','platform'=>'server','client'=>'local.playground','name'=>'PHP demo',
    'enabled'=>true,'share_auth'=>true,'share_data'=>true,'scopes'=>App\Cloud\Projects::SCOPES,
    'daily'=>2000,'storage_mb'=>0,'local_mb'=>3,'allowed_backends'=>['local'],'default_storage'=>'local',
    'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0])['secret'];
file_put_contents($local.'demo-app.key',$key);
if (!is_dir($local.'sessions')) mkdir($local.'sessions',0700,true);
echo "Local demo App ready\n";
