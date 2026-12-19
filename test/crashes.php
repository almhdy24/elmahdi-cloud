<?php
declare(strict_types=1);
use App\Cloud\{Control,Store,Fault,Crashes};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function rejects(string $code,callable $test):void {
    try { $test(); } catch (Fault $e) { verify($e->getMessage()===$code,$e->getMessage()); return; }
    throw new RuntimeException('expected '.$code);
}
$dir=sys_get_temp_dir().'/cr'.bin2hex(random_bytes(4));mkdir($dir,0700);
$db=Control::init($dir.'/c.sqlite');
$app=['pid'=>'p1','slug'=>'demo','platform'=>'android'];
$c=new Crashes($db);
$in=['message'=>'Null check failed','stack'=>"a.dart:10\nb.dart:20\nc.dart:30\nd.dart:40\nnoise 1",'version'=>'1.2.0'];
verify($c->report($app,$in)['new']===true);
// Same crash with different noise below the top lines folds into one row.
verify($c->report($app,['stack'=>"a.dart:10\nb.dart:20\nc.dart:30\nd.dart:40\nnoise 2"]+$in)['new']===false);
$c->report($app,['version'=>'1.3.0']+$in);                 // another version is another crash
$c->report(['pid'=>'p2']+$app,$in);                        // another project is separate
$rows=Crashes::list($db,'p1');
verify(count($rows)===2 && array_sum(array_column($rows,'total'))===3 && count(Crashes::list($db,'p2'))===1,'folding and isolation');
rejects('invalid_version',fn()=>$c->report($app,['version'=>'v1']+$in));
rejects('invalid_crash',fn()=>$c->report($app,['user_email'=>'a@b.c']+$in));
rejects('invalid_input',fn()=>$c->report($app,['message'=>'']+$in));
// Daily cap per app, with the time to wait.
$db->query('UPDATE crash_days SET total=199');
$c->report($app,['message'=>'one more']+$in);
try { $c->report($app,['message'=>'over']+$in); verify(false,'cap'); }
catch (Fault $e) { verify($e->getMessage()==='too_many' && $e->getCode()===429 && $e->details['retry_after']>0); }
// Only the newest 100 distinct crashes are kept per app.
$db->query('UPDATE crash_days SET total=0');
for ($i=0;$i<105;$i++) { if ($i%150===0) $db->query('UPDATE crash_days SET total=0'); $c->report($app,['message'=>'m'.$i]+$in); }
verify($db->one("SELECT count(*) n FROM crashes WHERE pid='p1'")['n']===100,'pruned to 100');
array_map('unlink',glob($dir.'/*'));rmdir($dir);
echo "PASS crash reports: folding, validation, daily cap, retention\n";
