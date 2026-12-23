<?php
declare(strict_types=1);
use App\Cloud\{Control,Store,Projects,Fault,SqliteDatabase};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v):void { if (!$v) throw new RuntimeException('assertion failed'); }
function rejects(string $code,callable $test):void {
    try { $test(); } catch (Fault $e) { verify($e->getMessage()===$code);return; }
    throw new RuntimeException('expected '.$code);
}
if (isset($argv[1])) {
    [$path,$input,$start]=json_decode(stream_get_contents(STDIN));
    $alice=new SqliteDatabase(new Store($path),'alice');
    while (microtime(true)<$start) usleep(1000);
    try {$alice->documents('notes',(array)$input);exit(0);}
    catch (Fault $e) {exit($e->getMessage()==='stale'?1:2);}
}
$root=sys_get_temp_dir().'/db-'.bin2hex(random_bytes(8)).'/';
mkdir($root,0700);
try {
$control=Control::init($root.'control');
$projects=new Projects($control,$root);
foreach ([['example','dev'],['example','prod'],['another','dev']] as [$project,$env]) {
    $projects->handle('create',compact('project','env')+['type'=>'other','name'=>'Example']);
    $p=$projects->find($project,$env);
    foreach (['alpha','beta'] as $slug) {
        $projects->handle('application',['project'=>$project,'env'=>$env,'version'=>$projects->find($project,$env)['version'],
            'app'=>$slug,'name'=>$slug,'client'=>'app.'.$slug,'platform'=>'android','share_auth'=>true,'share_data'=>false,
            'daily'=>20,'storage_mb'=>1,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'enabled'=>true,'scopes'=>['documents.read']]);
        $app=$projects->platform()->app($p['id'],$slug);
        verify($projects->location($p,$app,'auth')===$projects->location($p,null,'auth'));
        $stores[$project.$env.$slug]=$projects->storeFor($p,$app,'data');
    }
}
verify(count(array_unique(array_map(fn($db)=>$db->path,$stores)))===6);
$store=$stores['exampledevalpha'];
$owner=$projects->database($store,null);
$alice=$projects->database($store,'alice');
$bob=$projects->database($store,'bob');
$schema=['name'=>'notes','schema'=>['code'=>'string','done'=>'boolean'],'unique'=>['code'],'indexes'=>['done']];
rejects('denied',fn()=>$bob->define($schema));
$owner->define($schema);
$create=['op'=>'create','subject'=>'bob','data'=>(object)['code'=>'one','done'=>true]];
$doc=$alice->documents('notes',$create);
rejects('duplicate',fn()=>$alice->documents('notes',$create));
$bob->documents('notes',$create);
rejects('invalid_document',fn()=>$alice->documents('notes',['data'=>(object)['code'=>'bad','done'=>1]]+$create));
rejects('invalid_document',fn()=>$alice->documents('notes',['data'=>(object)['code'=>'bad','done'=>false,'extra'=>1]]+$create));
rejects('invalid_limit',fn()=>$alice->documents('notes',['op'=>'list','limit'=>21]));
rejects('invalid_index',fn()=>$owner->define(['indexes'=>['missing'],'schema_version'=>1]+$schema));
rejects('schema_in_use',fn()=>$owner->define(['schema'=>['code'=>'string','done'=>'string'],'schema_version'=>1]+$schema));
$owner->define(['schema_version'=>1]+$schema);
rejects('stale',fn()=>$alice->documents('notes',['schema_version'=>1]+$create));
$get=['op'=>'get','id'=>$doc['id']];
verify($alice->documents('notes',$get)['documents'][0]['subject']==='alice');
rejects('not_found',fn()=>$bob->documents('notes',$get));
rejects('not_found',fn()=>$projects->database($store,'server:alpha')->documents('notes',$get));
rejects('stale',fn()=>$bob->documents('notes',['op'=>'delete']+$doc));
$edit=['op'=>'edit','data'=>(object)['code'=>'updated','done'=>false],'id'=>$doc['id'],'revision'=>1];
rejects('stale',fn()=>$bob->documents('notes',$edit));
foreach ($stores as $db) {
    if ($db===$store) continue;
    $projects->database($db,null)->define($schema);
    rejects('not_found',fn()=>$projects->database($db,'alice')->documents('notes',$get));
}
for ($i=0;$i<25;$i++) $alice->documents('notes',['data'=>(object)['code'=>'item'.$i,'done'=>false]]+$create);
$list=['op'=>'list','limit'=>15];
$one=$alice->documents('notes',$list);
$two=$alice->documents('notes',['after'=>$one['next']]+$list);
verify(count(array_unique(array_column([...$one['documents'],...$two['documents']],'id')))===26 && !$two['next']);
verify(count($alice->documents('notes',['field'=>'done','equals'=>true]+$list)['documents'])===1);
$plan=$store->one("EXPLAIN QUERY PLAN SELECT * FROM documents WHERE collection='notes' AND subject=? AND json_extract(data,'$.code')=? AND id>? ORDER BY id LIMIT 21",['alice','one','']);
verify(str_contains($plan['detail'],'doc_'));
$pr=['project'=>'example','env'=>'dev','target'=>'alpha'];
$change=fn($a,$in=[])=>$projects->handle($a,$pr+['version'=>$projects->find('example','dev')['version']]+$in);
$backup=$change('backup');
verify($projects->handle('view',$pr+['section'=>'recovery'])['backup']['digest']===$backup['digest']);
$summary=$projects->handle('view',$pr+['section'=>'overview']);
verify($summary['collection_count']===1 && $summary['used']===0 && $summary['backup']['bytes']>0);
verify($summary['published']==='[]' && !isset($summary['backup']['digest']));
$start=microtime(true)+0.55;
$workers=[];
for ($i=0;$i<2;$i++) {
    $workers[]=proc_open([PHP_BINARY,__FILE__,'worker'],[0=>['pipe','r']],$pipes);
    fwrite($pipes[0],json_encode([$store->path,$edit,$start]));fclose($pipes[0]);
}
$codes=array_map('proc_close',$workers);sort($codes);
verify($codes===[0,1]);
rejects('pause_first',fn()=>$change('restore',$backup));
$change('settings',['enabled'=>false,'services'=>['database'],'type'=>'other','quota'=>5,'name'=>'Example']);
rejects('wrong_digest',fn()=>$change('restore',['digest'=>'wrong']));
$before=(new Store($store->path))->one('SELECT count(*) n, coalesce(sum(revision),0) r FROM documents');
$change('restore',$backup);
$safety=new Store(preg_replace('/\.sqlite$/','',$store->path).'.prerestore.backup');
verify($safety->one('SELECT count(*) n, coalesce(sum(revision),0) r FROM documents')===$before);
verify($safety->one('PRAGMA integrity_check')['integrity_check']==='ok');
$restored=$projects->database(new Store($store->path),'alice');
$record=$restored->documents('notes',$get)['documents'][0];
verify($record['revision']===3 && $record['data']->code==='one');
rejects('stale',fn()=>$restored->documents('notes',$edit));
try { $restored->documents('notes',$edit); verify(false); }
catch (Fault $e) { verify($e->details['revision']===$record['revision'] && $e->details['current']->code==='one'); }
rejects('duplicate',fn()=>$restored->documents('notes',$create));
// Backups: the last three are kept, an older one is dropped only by a fourth, restore accepts any kept digest.
$digests=[];
for ($i=0;$i<4;$i++) {
    $projects->database(new Store($store->path),'alice')->documents('notes',['data'=>(object)['code'=>'round'.$i,'done'=>false]]+$create);
    $made=$change('backup');
    $digests[]=$made['digest'];
    verify($made['kept']===min($i+2,3) && $made['dropped']===($i>=2));
}
$listed=array_column($projects->handle('view',$pr+['section'=>'recovery'])['backups'],'digest');
verify($listed===[$digests[3],$digests[2],$digests[1]]);
rejects('wrong_digest',fn()=>$change('restore',['digest'=>$digests[0]]));
$change('restore',['digest'=>$digests[1]]);
verify(is_file(preg_replace('/\.sqlite$/','',$store->path).'.prerestore.backup'));
// Change feed: one entry per document after a cursor, deletions as tombstones, nothing from other people.
// The restore above replaced the file, so use fresh handles.
$store=new Store($store->path);
$alice=$projects->database($store,'alice');
$bob=$projects->database($store,'bob');
$owner=$projects->database($store,null);
$cursor=$alice->documents('notes',['op'=>'changes'])['cursor'];
$mk=fn($c)=>['op'=>'create','data'=>(object)['code'=>$c,'done'=>false]];
$feedDoc=$alice->documents('notes',$mk('feed-1'))['id'];
$bob->documents('notes',$mk('feed-bob'));
$alice->documents('notes',['op'=>'edit','id'=>$feedDoc,'revision'=>1,'data'=>(object)['code'=>'feed-1','done'=>true]]);
$feed=$alice->documents('notes',['op'=>'changes','after'=>$cursor]);
verify(count($feed['changes'])===1 && $feed['changes'][0]['id']===$feedDoc && $feed['changes'][0]['revision']===2
    && $feed['changes'][0]['data']->done===true && !$feed['changes'][0]['deleted'] && !$feed['more'] && !$feed['reset']);
$alice->documents('notes',['op'=>'delete','id'=>$feedDoc,'revision'=>2]);
$gone=$alice->documents('notes',['op'=>'changes','after'=>$feed['cursor']]);
verify(count($gone['changes'])===1 && $gone['changes'][0]['deleted']===true && !isset($gone['changes'][0]['data']));
verify($alice->documents('notes',['op'=>'changes','after'=>$gone['cursor']])['changes']===[]);
verify(count($owner->documents('notes',['op'=>'changes','after'=>$cursor])['changes'])===2);   // the tombstone and bob's document
rejects('invalid_limit',fn()=>$alice->documents('notes',['op'=>'changes','limit'=>101]));
// A store fed by the old code (rows pruned by age, no change_meta yet): an old cursor below what survived is reset.
// Pruning since A4 keeps live documents and tombstones; see test/change-feed.php.
$store->query('DELETE FROM changes WHERE seq<=?',[$cursor]);
$store->query('DROP TABLE IF EXISTS change_meta');
$alice=$projects->database(new Store($store->path),'alice');
verify($alice->documents('notes',['op'=>'changes','after'=>max(1,$cursor-5)])['reset']===true);
echo "PASS change feed, account-only sharing, tenant boundaries, schema history, type checks, per-user uniqueness, indexed filters, pagination, race, restore\n";
} finally {
    foreach (glob($root.'*') as $f) unlink($f);
    rmdir($root);
}
