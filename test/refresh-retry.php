<?php
declare(strict_types=1);
// B3: a refresh reply lost on a weak network must not sign the person out everywhere. A spent refresh token presented again
// after the 30 s grace window is a retry when the pair it was exchanged for was never refreshed: that unused pair is replaced.
// It is theft (every session ends) when the replacement was itself refreshed, i.e. both old and new were used.
use App\Cloud\{Store,Fault,Identity};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function code(callable $f):string { try { $f(); return 'ok'; } catch (Fault $e) { return $e->getMessage(); } }
$dir=sys_get_temp_dir().'/rr'.bin2hex(random_bytes(4));mkdir($dir,0700);
try {
    Store::init($dir.'/a.sqlite','project');
    $db=new Store($dir.'/a.sqlite');
    $in=['email'=>'a@example.com','password'=>'a-long-enough-pass','device'=>'Pixel 7'];
    Identity::handle($db,'register',$in,'');
    $other=Identity::handle($db,'login',['device'=>'Laptop']+$in,'');          // a second device of the same person
    $age=fn()=>$db->query('UPDATE used_refresh SET used=used-120');
    // Lost reply: the phone refreshed, never got the answer, and retries two minutes later with the old token.
    $first=Identity::handle($db,'login',$in,'');
    $lost=Identity::handle($db,'refresh',['refresh'=>$first['refresh']],'');
    $age();
    $retry=Identity::handle($db,'refresh',['refresh'=>$first['refresh']],'');
    verify(isset($retry['access']) && Identity::subject($db,$retry['access'])===$first['id'],'the retry gets a working pair');
    verify(code(fn()=>Identity::subject($db,$lost['access']))==='unauthorized','the never-received pair is replaced');
    verify(Identity::subject($db,$other['access'])===$first['id'],'the other device stays signed in');
    $device=$db->one('SELECT device FROM tokens WHERE access=?',[hash('sha256',$retry['access'])])['device'];
    verify($device==='Pixel 7','the replacement keeps the device name');
    // The retry can itself be retried (a second lost reply).
    $age();
    $again=Identity::handle($db,'refresh',['refresh'=>$first['refresh']],'');
    verify(isset($again['access']) && code(fn()=>Identity::subject($db,$retry['access']))==='unauthorized','a second retry works too');
    // Theft: the replacement was refreshed (so it was used), then the old token shows up again: every session ends.
    $a=Identity::handle($db,'login',$in,'');
    $b=Identity::handle($db,'refresh',['refresh'=>$a['refresh']],'');
    $c=Identity::handle($db,'refresh',['refresh'=>$b['refresh']],'');
    $age();
    verify(code(fn()=>Identity::handle($db,'refresh',['refresh'=>$a['refresh']],''))==='refresh_reuse','both old and new used: reuse');
    verify((int)$db->one('SELECT count(*) n FROM tokens')['n']===0,'every session of the person ends');
    verify(code(fn()=>Identity::subject($db,$c['access']))==='unauthorized','including the newest');
    echo "PASS refresh retry: a lost reply is retried after the grace window, theft still ends every session\n";
} finally {
    array_map('unlink',glob($dir.'/*'));rmdir($dir);
}
