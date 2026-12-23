<?php
declare(strict_types=1);
use App\Cloud\{Store,Fault,Identity,Passwords};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function rejects(string $code,callable $test):void {
    try { $test(); } catch (Fault $e) { verify($e->getMessage()===$code,$e->getMessage());return; }
    throw new RuntimeException('expected '.$code);
}
$hash=Passwords::hash('correct horse battery');
verify(password_verify('correct horse battery',$hash) && !Passwords::needsRehash($hash));
$info=password_get_info($hash);
verify(in_array($info['algoName'],['argon2id','bcrypt'],true) && ($info['algoName']!=='bcrypt' || $info['options']['cost']>=12));
verify(Passwords::needsRehash(password_hash('x',PASSWORD_BCRYPT,['cost'=>4])));
Passwords::decoy('anything');

$dir=sys_get_temp_dir().'/pw'.bin2hex(random_bytes(4));mkdir($dir,0700);
Store::init($dir.'/a.sqlite','project');
$db=new Store($dir.'/a.sqlite');
$in=['email'=>'Owner@Example.com','password'=>'a-long-enough-pass','device'=>'t'];
Identity::handle($db,'register',$in,'');
// Simulate an account created with a weaker hash, then log in.
$db->query('UPDATE users SET password=?',[password_hash('a-long-enough-pass',PASSWORD_BCRYPT,['cost'=>4])]);
Identity::handle($db,'login',$in,'');
$stored=$db->one('SELECT password FROM users')['password'];
verify(!Passwords::needsRehash($stored) && password_verify('a-long-enough-pass',$stored),'rehash on login');
rejects('credentials',fn()=>Identity::handle($db,'login',['email'=>'nobody@example.com']+$in,''));
rejects('credentials',fn()=>Identity::handle($db,'login',['password'=>'wrong-password-123']+$in,''));
// Refresh rotation: a spent refresh token revokes every session once the 30 s retry window has passed.
$first=Identity::handle($db,'login',$in,'');
$second=Identity::handle($db,'refresh',['refresh'=>$first['refresh']],'');
verify($second['refresh']!==$first['refresh']);
// A retry within 30 s (a lost reply, or two requests refreshing at once) gets a fresh pair instead of a logout.
$retry=Identity::handle($db,'refresh',['refresh'=>$first['refresh']],'');
verify($retry['refresh']!==$second['refresh'] && Identity::subject($db,$retry['access'])===$first['id']);
verify(Identity::subject($db,$second['access'])===$first['id']);
// The table is created by the first refresh; created here too so a missing reuse check fails on the assertion below, not on SQL.
$db->query('CREATE TABLE IF NOT EXISTS used_refresh(digest TEXT PRIMARY KEY,subject TEXT NOT NULL,used INTEGER NOT NULL,until_at INTEGER NOT NULL)');
// Since B3 (docs/AUDIT/REVIEW-2026-12-23.md) a late retry is theft only when the replacement was used too: here `second` is
// refreshed, then the spent `first` shows up after the grace window. A late retry with an unused replacement is in test/refresh-retry.php.
$third=Identity::handle($db,'refresh',['refresh'=>$second['refresh']],'');
$db->query('UPDATE used_refresh SET used=used-120');
rejects('refresh_reuse',fn()=>Identity::handle($db,'refresh',['refresh'=>$first['refresh']],''));
verify($db->one('SELECT count(*) n FROM tokens')['n']===0);
rejects('unauthorized',fn()=>Identity::subject($db,$third['access']));
// Reset and verification: single-use codes, expiry, hashed at rest, sessions end after a reset.
$codes=[];
$mail=function($to,$purpose,$code) use (&$codes){$codes[$purpose]=$code;};
$who=Identity::handle($db,'login',$in,'');
Identity::handle($db,'request-reset',['email'=>'owner@example.com'],'',$mail);
Identity::handle($db,'request-reset',['email'=>'nobody@example.com'],'',$mail);       // same reply, nothing sent
verify(count($codes)===1 && !$db->one('SELECT 1 FROM challenges WHERE digest=?',[$codes['reset']]));
rejects('invalid_code',fn()=>Identity::handle($db,'reset',['code'=>str_repeat('a',40),'password'=>'reset-new-password']+$in,''));
rejects('invalid_code',fn()=>Identity::handle($db,'verify',['code'=>$codes['reset']],''));          // wrong purpose
Identity::handle($db,'reset',['code'=>$codes['reset'],'password'=>'reset-new-password'],'');
rejects('invalid_code',fn()=>Identity::handle($db,'reset',['code'=>$codes['reset'],'password'=>'yet-another-password'],''));
rejects('credentials',fn()=>Identity::handle($db,'login',$in,''));
rejects('unauthorized',fn()=>Identity::subject($db,$who['access']));
$in['password']='reset-new-password';
Identity::handle($db,'login',$in,'');
Identity::handle($db,'request-verification',['email'=>'owner@example.com'],'',$mail);
$db->query('UPDATE challenges SET expires=expires-2000');
rejects('invalid_code',fn()=>Identity::handle($db,'verify',['code'=>$codes['verify']],''));
Identity::handle($db,'request-verification',['email'=>'owner@example.com'],'',$mail);
Identity::handle($db,'verify',['code'=>$codes['verify']],'');
verify($db->one('SELECT verified v FROM users WHERE email=?',['owner@example.com'])['v']===1);
// Account deletion removes the account, its sessions, documents and files, and nobody else's.
Store::init($dir.'/data.sqlite','project');
$data=new Store($dir.'/data.sqlite');
$a=Identity::handle($db,'login',$in,'');
$other=Identity::handle($db,'register',['email'=>'other@example.com','password'=>'another-long-pass','device'=>'t'],'');
$data->query("INSERT INTO collections VALUES('notes','{}')");
foreach ([[$a['id'],'1'],[$a['id'],'2'],[$other['id'],'3']] as [$who,$n]) {
    $data->query("INSERT INTO documents VALUES(?,?,?,?,1,0)",['d'.$n,'notes',$who,'{}']);
    $data->query("INSERT INTO files VALUES(?,?,?,?,?,?,0,x'00',0)",['f'.$n,$who,'n','','text/plain',1]);
}
rejects('credentials',fn()=>Identity::delete($db,$data,$a['access'],['password'=>'wrong-password-123']));
verify($db->one('SELECT count(*) n FROM users WHERE id=?',[$a['id']])['n']===1);
Identity::delete($db,$data,$a['access'],['password'=>'reset-new-password']);
verify($db->one('SELECT count(*) n FROM users WHERE id=?',[$a['id']])['n']===0);
verify($db->one('SELECT count(*) n FROM tokens WHERE subject=?',[$a['id']])['n']===0);
verify($data->one('SELECT count(*) n FROM documents WHERE subject=?',[$a['id']])['n']===0);
verify($data->one('SELECT count(*) n FROM files WHERE subject=?',[$a['id']])['n']===0);
verify($data->one('SELECT count(*) n FROM documents')['n']===1 && $data->one('SELECT count(*) n FROM files')['n']===1);
rejects('unauthorized',fn()=>Identity::delete($db,$data,$a['access'],['password'=>'reset-new-password']));
array_map('unlink',glob($dir.'/*'));rmdir($dir);
echo "PASS password hashing, rehash on login, decoy for unknown accounts, refresh reuse detection, reset and verification codes, account deletion\n";
