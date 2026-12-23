<?php
declare(strict_types=1);
// A4: the change feed must never hide documents that still exist. Rows older than 30 days are pruned only when they are
// tombstones or superseded; `reset` follows the highest pruned tombstone; an old store is backfilled once.
use App\Cloud\{Control,Store,Fault,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$root=sys_get_temp_dir().'/feed-'.bin2hex(random_bytes(6)).'/';mkdir($root,0700);
try {
$control=Control::init($root.'control');
$projects=new Projects($control,$root);
$projects->handle('create',['project'=>'ex','env'=>'dev','type'=>'other','name'=>'Ex']);
$p=$projects->find('ex','dev');
$projects->handle('application',['project'=>'ex','env'=>'dev','version'=>$p['version'],'app'=>'alpha','name'=>'alpha','client'=>'app.alpha','platform'=>'android',
    'share_auth'=>true,'share_data'=>false,'daily'=>20,'storage_mb'=>1,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'enabled'=>true,'scopes'=>['documents.read']]);
$store=$projects->storeFor($p,$projects->platform()->app($p['id'],'alpha'),'data');
$projects->database($store,null)->define(['name'=>'notes','schema'=>['code'=>'string','done'=>'boolean'],'indexes'=>[]]);
$alice=$projects->database($store,'alice');$bob=$projects->database($store,'bob');
$mk=fn($c)=>['op'=>'create','data'=>(object)['code'=>$c,'done'=>false]];
$all=function ($db,int $after=0): array { $ids=[];$reset=false;
    do { $page=$db->documents('notes',['op'=>'changes','after'=>$after,'limit'=>5]); $reset=$reset||$page['reset'];
        foreach ($page['changes'] as $c) { if ($c['deleted']) unset($ids[$c['id']]); else $ids[$c['id']]=$c['revision']; }
        $after=$page['cursor']; } while ($page['more']);
    return [$ids,$after,$reset]; };
$age=function () use ($store) { $store->query('UPDATE changes SET created=created-31*86400'); if ($store->has('table','change_meta')) $store->query("DELETE FROM change_meta WHERE name='pruned'"); };
// Bob writes once and is then quiet for a month.
$bobDoc=$bob->documents('notes',$mk('bob-1'))['id'];
[, $bobCursor]=$all($bob);
$ids=[];
for ($i=0;$i<12;$i++) $ids[]=$alice->documents('notes',$mk('a'.$i))['id'];
for ($r=1;$r<=3;$r++) $alice->documents('notes',['op'=>'edit','id'=>$ids[0],'revision'=>$r,'data'=>(object)['code'=>'a0','done'=>$r%2===1]]);
[, $returning]=$all($alice);              // a phone that has everything so far
$alice->documents('notes',['op'=>'delete','id'=>$ids[11],'revision'=>1]);
[, $sawDelete]=$all($alice);              // a phone that also saw the deletion
// A month passes; the next write prunes.
$age();
$alice->documents('notes',$mk('fresh'));
verify((int)$store->one('SELECT count(*) n FROM changes WHERE id=?',[$ids[0]])['n']===1,'superseded rows of an edited document are pruned');
verify((int)$store->one('SELECT count(*) n FROM changes WHERE id=?',[$ids[11]])['n']===1,'the tombstone is kept');
verify((int)$store->one('SELECT count(*) n FROM changes WHERE id=?',[$ids[1]])['n']===1,'the newest row of an untouched live document is kept');
// A new phone, paging 5 at a time, gets every live document and is never reset.
[$got,,$reset]=$all($alice);
verify(count($got)===12 && !$reset && !isset($got[$ids[11]]) && $got[$ids[0]]===4,'a new phone receives all 12 live documents ('.count($got).', reset '.json_encode($reset).')');
// A returning phone learns about the month-old deletion, without a reset.
$page=$alice->documents('notes',['op'=>'changes','after'=>$returning,'limit'=>100]);
$tomb=array_values(array_filter($page['changes'],fn($c)=>$c['id']===$ids[11]));
verify(!$page['reset'] && count($tomb)===1 && $tomb[0]['deleted']===true,'the returning phone learns about the deletion');
// A phone that saw the deletion gets only what is new.
[$new,,$reset]=$all($alice,$sawDelete);
verify(!$reset && count($new)===1,'a phone past the deletion gets only the new document ('.count($new).')');
// Bob, quiet for a month, still has his document from his old cursor's point of view and from 0.
[$bobAll,,$bobReset]=$all($bob);
verify(!$bobReset && $bobAll===[$bobDoc=>1],'the quiet user still gets his month-old document');
$bobPage=$bob->documents('notes',['op'=>'changes','after'=>$bobCursor]);
verify(!$bobPage['reset'] && $bobPage['changes']===[],'the quiet user is not reset and has nothing new');
// Migration of a store fed by the old code, which deleted every row older than 30 days: here the first 5 rows are gone
// (bob's document and some of alice's among them) and the store has no change_meta yet.
$store->query('DELETE FROM changes WHERE seq<=5');
$store->query('DROP TABLE change_meta');
$oldest=(int)$store->one('SELECT min(seq) n FROM changes')['n'];
verify($oldest>5,'old pruning simulated');
$alice=$projects->database(new Store($store->path),'alice');$bob=$projects->database(new Store($store->path),'bob');
[$got,,$reset]=$all($alice);
verify(count($got)===12 && !$reset,'backfill restores alice\'s documents missing from the feed; paging from 0 is not reset ('.count($got).')');
[$bobAll,,$bobReset]=$all($bob);
verify($bobAll===[$bobDoc=>1] && !$bobReset,'backfill restores bob\'s document');
verify($alice->documents('notes',['op'=>'changes','after'=>3])['reset']===true,'a cursor below the oldest surviving row of the old feed is reset (as before)');
verify($alice->documents('notes',['op'=>'changes','after'=>$oldest-1])['reset']===false,'a cursor at the horizon is not reset');
$rows=(int)$store->one('SELECT count(*) n FROM changes')['n'];
$alice->documents('notes',['op'=>'changes']);
$projects->database(new Store($store->path),'alice')->documents('notes',['op'=>'changes']);
verify((int)$store->one('SELECT count(*) n FROM changes')['n']===$rows,'backfill runs once');
echo "PASS change feed: live documents and tombstones never pruned, superseded rows pruned, new/returning/quiet clients, backfill once\n";
} finally {
    foreach (glob($root.'*') as $f) unlink($f);
    rmdir($root);
}
