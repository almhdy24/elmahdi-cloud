<?php
declare(strict_types=1);
use App\Cloud\{Control,Store,Fault,Owner,Projects};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$root=sys_get_temp_dir().'/own'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$control=Control::init($root.'control');
$auth=['hash'=>\App\Cloud\Passwords::hash('correct-owner-password'),'secret'=>'JBSWY3DPEHPK3PXP','sign'=>bin2hex(random_bytes(32))];
$owner=new Owner($control,$auth,true);
$actions=fn()=>array_column($control->rows('SELECT action FROM audit WHERE pid IS NULL ORDER BY id'),'action');
try { $owner->handle('login',['password'=>'wrong','otp'=>'000000']); verify(false); } catch (Fault $e) { verify($e->getMessage()==='credentials'); }
verify($actions()===['owner-login-failed']);
// A live session lets logout be recorded.
$token='t'.bin2hex(random_bytes(8));$_COOKIE['ec_preview']=$token;
$control->query('INSERT INTO sessions VALUES(?,?,?,?,?)',[hash('sha256',$token),time(),time(),time()+3600,3600]);
@$owner->handle('logout',[]);
verify($actions()===['owner-login-failed','owner-logout']);
verify($control->one('SELECT count(*) n FROM sessions')['n']===0);
// Unauthenticated calls (401) leave no row.
try { $owner->handle('sessions',[]); verify(false); } catch (Fault $e) { verify($e->getMessage()==='session'); }
verify(count($actions())===2);
// Old owner events are pruned.
$control->query('INSERT INTO audit(pid,action,created) VALUES(NULL,?,?)',['owner-login',time()-100*86400]);
try { $owner->handle('login',['password'=>'wrong','otp'=>'000000']); } catch (Fault) {}
verify(!in_array('owner-login',$actions(),true));
// Deleting a file needs the password; listing and reversible user changes do not.
$token2='t'.bin2hex(random_bytes(8));$_COOKIE['ec_preview']=$token2;
$control->query('INSERT INTO sessions VALUES(?,?,?,?,?)',[hash('sha256',$token2),time(),time(),time()+3600,3600]);
try { $owner->handle('file',['op'=>'delete','id'=>'x']); verify(false); } catch (Fault $e) { verify($e->getMessage()==='credentials'); }
try { $owner->handle('file',['op'=>'delete','id'=>'x','password'=>'wrong']); verify(false); } catch (Fault $e) { verify($e->getMessage()==='credentials'); }
verify($owner->handle('file',['op'=>'delete','id'=>'x','password'=>'correct-owner-password'])===null);
verify($owner->handle('file',['op'=>'list'])===null);
verify($owner->handle('user',['op'=>'disable','id'=>'x'])===null);
// Step-up for push: a broadcast (or any audience beyond one installation) needs the password again; a count, a single installation,
// continuing or cancelling an already authorized send do not.
$all=['app'=>'a','audience'=>['type'=>'all']];
try { $owner->handle('push-send',$all); verify(false); } catch (Fault $e) { verify($e->getMessage()==='credentials','push all needs password'); }
try { $owner->handle('push-send',$all+['password'=>'wrong']); verify(false); } catch (Fault $e) { verify($e->getMessage()==='credentials','push all wrong password'); }
verify($owner->handle('push-send',$all+['password'=>'correct-owner-password'])===null,'push all with password');
foreach ([['type'=>'topic','topic'=>'news'],['type'=>'platform','platform'=>'android'],['type'=>'account','account'=>'u1'],['type'=>'version','min'=>'1.0.0']] as $a) {
    try { $owner->handle('push-send',['app'=>'a','audience'=>$a]); verify(false); } catch (Fault $e) { verify($e->getMessage()==='credentials','push '.$a['type'].' needs password'); }
}
try { $owner->handle('push-send',['app'=>'a']); verify(false); } catch (Fault $e) { verify($e->getMessage()==='credentials','push without audience is not exempt'); }
verify($owner->handle('push-send',['app'=>'a','audience'=>['type'=>'installation','installation'=>str_repeat('a',64)]])===null,'single installation is frictionless');
verify($owner->handle('push-send',$all+['dry_run'=>true])===null,'dry run is frictionless');
verify($owner->handle('push-send',['message'=>str_repeat('a',32),'continue'=>true])===null,'continue is frictionless');
verify($owner->handle('push-send',['message'=>str_repeat('a',32),'cancel'=>true])===null,'cancel is frictionless');
verify($owner->handle('push-list',[])===null,'history is frictionless');
// Health: structured checks, no secrets, integrity of the control database.
$h=App\Cloud\Health::check($control,$root);
verify($h['integrity']==='ok' && is_array($h['problems']) && isset($h['php']['version']) && $h['extensions']['sqlite3']===true);
verify(!str_contains(json_encode($h),$root));
// A weak owner hash is upgraded on successful login and still verifies afterwards.
$file=$root.'owner.php';
$weak=['hash'=>password_hash('correct-owner-password',PASSWORD_BCRYPT,['cost'=>4])]+$auth;
file_put_contents($file,"<?php\nreturn ".var_export($weak,true).";\n");
$otp=(new PragmaRX\Google2FA\Google2FA())->getCurrentOtp($auth['secret']);
$upgrading=new Owner($control,$weak,true,$file);
@$upgrading->handle('login',['password'=>'correct-owner-password','otp'=>$otp]);
$saved=require $file;
verify(!App\Cloud\Passwords::needsRehash($saved['hash']) && password_verify('correct-owner-password',$saved['hash']));
verify($saved['secret']===$auth['secret'] && $saved['sign']===$auth['sign']);
verify((fileperms($file)&0777)===0600);
// The host health check works before the first project exists (first-run console).
$empty=sys_get_temp_dir().'/own'.bin2hex(random_bytes(4)).'/';mkdir($empty,0700);
$fresh=Control::init($empty.'control');
$health=(new Projects($fresh,$empty,''))->handle('health',[]);
verify(is_array($health['problems']) && isset($health['php']['version']) && $health['integrity']==='ok','health on an empty control database');
array_map('unlink',glob($empty.'*'));rmdir($empty);
array_map('unlink',glob($root.'*'));rmdir($root);
echo "PASS owner audit, 90-day prune, owner hash upgrade on login, health before first project\n";
