<?php
declare(strict_types=1);
use App\Cloud\{Control,Passwords};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$root=sys_get_temp_dir().'/rec'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$auth=['hash'=>Passwords::hash('old-password-123'),'secret'=>'JBSWY3DPEHPK3PXP','sign'=>bin2hex(random_bytes(32))];
file_put_contents($root.'owner.php',"<?php\nreturn ".var_export($auth,true).";\n");
$db=Control::init($root.'control.sqlite');
$db->query('INSERT INTO sessions VALUES(?,?,?,?,?)',['d1',time(),time(),time()+3600,3600]);
$db->query('UPDATE owner SET step=99999999 WHERE id=1');
file_put_contents($root.'rate-ab','{}');
$run=fn(string $args)=>shell_exec('php '.escapeshellarg(__DIR__.'/../tools/recover-owner.php').' '.$args.' 2>&1; echo "[rc=$?]"');
// Without --yes, or on a wrong folder, nothing changes.
verify(str_contains($run(escapeshellarg($root)),'[rc=1]') && (require $root.'owner.php')==$auth,'refuses without --yes');
verify(str_contains($run(escapeshellarg($root.'nope').' --yes'),'[rc=1]'),'wrong folder');
$out=$run(escapeshellarg($root).' --yes');
verify(str_contains($out,'[rc=0]') && preg_match('/New owner password: (\S{28})/',$out,$p) && preg_match('/authenticator key[^:]*: (\S+)/',$out,$t),'prints new credentials: '.$out);
$new=require $root.'owner.php';
verify($new['sign']===$auth['sign'],'signing secret kept, so licenses and connectors keep working');
verify(password_verify($p[1],$new['hash']) && !password_verify('old-password-123',$new['hash']),'new password works, old does not');
verify($new['secret']!==$auth['secret'] && $new['secret']===$t[1],'new authenticator seed');
verify(!str_contains(file_get_contents($root.'owner.php'),$p[1]),'plain password never written');
verify(decoct(fileperms($root.'owner.php')&0777)==='640' && !glob($root.'owner.php.*'),'mode 640, no temp file left');
$db=Control::open($root);
// On a MySQL console the tool does not touch the database: it prints the two SQL lines for phpMyAdmin instead.
if (Control::configured()!==null) verify(str_contains($out,'DELETE FROM sessions;') && str_contains($out,'UPDATE owner SET step=-1;'),'MySQL: prints the SQL for phpMyAdmin');
else verify($db->one('SELECT count(*) n FROM sessions')['n']===0 && $db->one('SELECT step FROM owner')['step']===-1,'every session ended, step reset');
verify(!glob($root.'rate-*'),'rate-limit counters cleared');
// Password only: the authenticator seed stays.
$out=$run(escapeshellarg($root).' --yes --password-only');$again=require $root.'owner.php';
verify($again['secret']===$new['secret'] && $again['hash']!==$new['hash'] && !str_contains($out,'authenticator key'),'--password-only');
echo "PASS break-glass owner recovery keeps the signing secret and replaces only the credentials\n";
