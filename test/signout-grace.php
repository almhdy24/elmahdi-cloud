<?php
declare(strict_types=1);
// C11: after a deliberate sign-out, a refresh token spent less than 30 s earlier must not open a new session.
use App\Cloud\{Store,Fault,Identity};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function code(callable $f):string { try { $f(); return 'ok'; } catch (Fault $e) { return $e->getMessage(); } }
$dir=sys_get_temp_dir().'/sg'.bin2hex(random_bytes(4));mkdir($dir,0700);
try {
    Store::init($dir.'/a.sqlite','project');
    $db=new Store($dir.'/a.sqlite');
    $in=['email'=>'a@example.com','password'=>'a-long-enough-pass','device'=>'Phone'];
    Identity::handle($db,'register',$in,'');
    $refresh=fn(array $t)=>code(fn()=>Identity::handle($db,'refresh',['refresh'=>$t['refresh']],''));
    // Sign out everywhere.
    $a=Identity::handle($db,'login',$in,'');$b=Identity::handle($db,'refresh',['refresh'=>$a['refresh']],'');
    Identity::handle($db,'logout-all',[],$b['access']);
    verify($refresh($a)==='unauthorized','logout-all: a token spent seconds ago opens nothing');
    // Sign out of one session: its spent predecessor is forgotten, other sessions are not affected.
    $other=Identity::handle($db,'login',$in,'');$o2=Identity::handle($db,'refresh',['refresh'=>$other['refresh']],'');
    $x=Identity::handle($db,'login',$in,'');$y=Identity::handle($db,'refresh',['refresh'=>$x['refresh']],'');
    Identity::handle($db,'logout',[],$y['access']);
    verify($refresh($x)==='unauthorized','logout: the session cannot come back through its old token');
    verify($refresh($other)==='ok','another session keeps its retry window');
    // Revoke a session from the list.
    $r=Identity::handle($db,'login',$in,'');$r2=Identity::handle($db,'refresh',['refresh'=>$r['refresh']],'');
    $sid=$db->one('SELECT id FROM tokens WHERE access=?',[hash('sha256',$r2['access'])])['id'];
    Identity::handle($db,'revoke',['id'=>$sid],$o2['access']);
    verify($refresh($r)==='unauthorized','revoke: the session cannot come back through its old token');
    // Suspended by the owner.
    $s=Identity::handle($db,'login',$in,'');Identity::handle($db,'refresh',['refresh'=>$s['refresh']],'');
    $uid=$db->one('SELECT id FROM users')['id'];
    Identity::manage($db,['id'=>$uid,'op'=>'disconnect']);
    verify($refresh($s)==='unauthorized','owner disconnect: no new session');
    echo "PASS sign-out: logout, logout-all, revoke and owner disconnect close the 30 s retry window\n";
} finally {
    array_map('unlink',glob($dir.'/*'));rmdir($dir);
}
