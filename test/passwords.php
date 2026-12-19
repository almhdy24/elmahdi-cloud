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
rejects('unauthorized',fn()=>Identity::handle($db,'refresh',['refresh'=>$first['refresh']],''));   // lost-reply retry
verify(Identity::subject($db,$second['access'])===$first['id']);
$db->query('UPDATE used_refresh SET used=used-120');
rejects('refresh_reuse',fn()=>Identity::handle($db,'refresh',['refresh'=>$first['refresh']],''));
verify($db->one('SELECT count(*) n FROM tokens')['n']===0);
rejects('unauthorized',fn()=>Identity::subject($db,$second['access']));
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
Identity::delete($db,$data,$a['access'],['password'=>'a-long-enough-pass']);
verify($db->one('SELECT count(*) n FROM users WHERE id=?',[$a['id']])['n']===0);
verify($db->one('SELECT count(*) n FROM tokens WHERE subject=?',[$a['id']])['n']===0);
verify($data->one('SELECT count(*) n FROM documents WHERE subject=?',[$a['id']])['n']===0);
verify($data->one('SELECT count(*) n FROM files WHERE subject=?',[$a['id']])['n']===0);
verify($data->one('SELECT count(*) n FROM documents')['n']===1 && $data->one('SELECT count(*) n FROM files')['n']===1);
rejects('unauthorized',fn()=>Identity::delete($db,$data,$a['access'],['password'=>'a-long-enough-pass']));
array_map('unlink',glob($dir.'/*'));rmdir($dir);
echo "PASS password hashing, rehash on login, decoy for unknown accounts, refresh reuse detection, account deletion\n";
