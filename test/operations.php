<?php
declare(strict_types=1);
use App\Cloud\{Control,Health,Operations,Store,SyncDb,SyncRelay};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
function verify(bool $ok,string $msg): void { if (!$ok) throw new RuntimeException($msg); }
$root=sys_get_temp_dir().'/ops'.bin2hex(random_bytes(6)).'/';
mkdir($root,0700);
$db=SyncDb::open($root);
for ($i=0;$i<4;$i++) {
    $db->query("INSERT INTO sync_groups(pid,app,gid,created) VALUES('p','a',?,1)",[(string)$i]);
    $db->query("INSERT INTO sync_nonces VALUES('s','d',?,1)",[(string)$i]);
}
$now=time()*1000;
$lookups=0;
$r=SyncRelay::purge($db,$now,function () use (&$lookups) { $lookups++; return true; },2);
verify($r['nonces']===2 && $lookups<=2,'bounded first batch');
SyncRelay::purge($db,$now,fn()=>false,2);
verify($db->one('SELECT min(id) first_id,count(*) n FROM sync_groups')===['first_id'=>1,'n'=>2],'cursor reaches later groups');
verify(!$db->one('SELECT 1 FROM sync_nonces'),'second batch');
if (!Control::configured()) {
    try { Control::open($root); } catch (Throwable) {}
    verify(Operations::report($root)['counters']['console_failures']===1,'missing console');
}
$control=Store::init($root.'control.sqlite','control');
Operations::job($root,'sync_purge',true,['entries'=>2],time()-100000);
Operations::job($root,'sync_purge',false);
$report=Health::check($control,$root)['operations'];
$j=$report['jobs']['sync_purge'];
verify($j['stale'] && $j['failed'] && $j['last_success']>0,'failure preserves stale success');
verify($report['jobs']['offsite_backup']['stale'],'missing job');
// Exercise the actual CLI in a disposable tree. The first run has no console.
if (!Control::configured()) {
    $api=realpath(__DIR__.'/../api.almhdy24.com');
    $tree=$root.'cli';
    $data=$tree.'/writable/cloud/';
    mkdir($data,0700,true);
    symlink($api.'/vendor',$tree.'/vendor');
    copy($api.'/sync-purge.php',$tree.'/sync-purge.php');
    SyncDb::open($data);
    $run=function () use ($tree) {
        $pid=pcntl_fork();
        if ($pid<0) throw new RuntimeException('fork failed');
        if (!$pid) { ob_start(static fn()=> ''); require $tree.'/sync-purge.php'; exit(0); }
        pcntl_waitpid($pid,$status);
        return pcntl_wexitstatus($status);
    };
    verify($run()===1 && Operations::report($data)['jobs']['sync_purge']['failed'],'console unavailable');
    $console=Store::init($data.'control.sqlite','control');
    verify($run()===0 && !Operations::report($data)['jobs']['sync_purge']['stale'],'successful CLI');
}
echo "PASS bounded purge, cursor and maintenance health\n";
