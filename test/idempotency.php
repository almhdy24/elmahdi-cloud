<?php
declare(strict_types=1);
use App\Cloud\{Store,Fault,Idempotency};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function rejects(string $code,callable $test):void {
    try { $test(); } catch (Fault $e) { verify($e->getMessage()===$code,$e->getMessage()); return; }
    throw new RuntimeException('expected '.$code);
}
$dir=sys_get_temp_dir().'/id'.bin2hex(random_bytes(4));mkdir($dir,0700);
Store::init($dir.'/c.sqlite','project');
$db=new Store($dir.'/c.sqlite');
$calls=0;
$work=function () use (&$calls) { return ['id'=>'doc'.(++$calls)]; };
[$first,$replayed]=Idempotency::run($db,'p/app/u','key-12345678','documents/notes',['op'=>'create','data'=>['b'=>1,'a'=>2]],$work);
verify($first['id']==='doc1' && !$replayed);
// Same key, same payload (even with another key order): stored result, work not run again.
[$again,$replayed]=Idempotency::run($db,'p/app/u','key-12345678','documents/notes',['data'=>['a'=>2,'b'=>1],'op'=>'create'],$work);
verify($again===$first && $replayed && $calls===1,'replay');
// Same key, different payload or route: refused. Another scope may reuse the key.
rejects('idempotency_mismatch',fn()=>Idempotency::run($db,'p/app/u','key-12345678','documents/notes',['op'=>'create','data'=>['a'=>3]],$work));
rejects('idempotency_mismatch',fn()=>Idempotency::run($db,'p/app/u','key-12345678','documents/other',['data'=>['a'=>2,'b'=>1],'op'=>'create'],$work));
[$other]=Idempotency::run($db,'p/app/v','key-12345678','documents/notes',['op'=>'create'],$work);
verify($other['id']==='doc2');
rejects('invalid_idempotency_key',fn()=>Idempotency::run($db,'s','short','r',[],$work));
// A failed attempt is not stored, so the retry runs.
try { Idempotency::run($db,'s','fail-1234567','r',[],fn()=>throw new Fault('busy',503)); } catch (Fault) {}
[$retry,$replayed]=Idempotency::run($db,'s','fail-1234567','r',[],$work);
verify(!$replayed && $retry['id']==='doc3');
// A request still running blocks the same key; an old unfinished one is taken over.
$db->query("INSERT INTO idempotency VALUES('s','busy-1234567',?,'pending',NULL,?)",[hash('sha256',"r\0[]"),time()]);
rejects('in_progress',fn()=>Idempotency::run($db,'s','busy-1234567','r',[],$work));
$db->query("UPDATE idempotency SET created=? WHERE key='busy-1234567'",[time()-60]);
[$taken,$replayed]=Idempotency::run($db,'s','busy-1234567','r',[],$work);
verify(!$replayed && $taken['id']==='doc4');
// Keys expire after 24 hours and are pruned on the next use.
$db->query("UPDATE idempotency SET created=? WHERE key='key-12345678'",[time()-Idempotency::TTL-5]);
[$fresh,$replayed]=Idempotency::run($db,'p/app/u','key-12345678','documents/notes',['op'=>'create','data'=>['a'=>3]],$work);
verify(!$replayed && $fresh['id']==='doc5','expired key accepts a new payload');
array_map('unlink',glob($dir.'/*'));rmdir($dir);
// F-15: old owner-scope records (their hash covered the owner password) are purged; app-side records stay.
$pw='hunter2-hunter2';
Idempotency::run($db,'owner/'.hash('sha256','[null,null]').'/push-purge','key-owner-0001','owner/push-purge',['what'=>'all','password'=>$pw],fn()=>['removed'=>0]);
Idempotency::run($db,'projectid/app/u','key-app-00001','documents/notes',['op'=>'create'],fn()=>['id'=>'x']);
verify($db->one("SELECT count(*) n FROM idempotency WHERE scope LIKE 'owner/%'")['n']===1);
verify(Idempotency::purgeOwner($db)===1 && $db->one("SELECT count(*) n FROM idempotency WHERE scope LIKE 'owner/%'")['n']===0,'owner records purged');
verify($db->one("SELECT count(*) n FROM idempotency WHERE scope='projectid/app/u'")['n']===1,'app records kept');
verify(Idempotency::purgeOwner($db)===0,'purging twice is harmless');
// The gateway no longer hands the password to the idempotency layer (the fix itself).
verify(str_contains(file_get_contents(__DIR__.'/../api.almhdy24.com/app/Controllers/Gateway.php'),"array_diff_key(\$in,['password'=>1])"),'password stripped before hashing');
echo "PASS idempotency replay, mismatch, failure retry, in-progress, expiry\n";
