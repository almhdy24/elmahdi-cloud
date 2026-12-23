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
// proc_open, not a shell: /bin/sh drops variables with dots in their names (database.default.* in CI).
$run=function (string $args): string {
    $argv=array_map(fn($a)=>trim($a,"'"),preg_split('/ (?=(?:[^\']*\'[^\']*\')*[^\']*$)/',$args));
    // getenv() without a name leaves out names with dots, so the database settings are added one by one.
    $env=getenv();
    foreach (['hostname','port','database','username','password','socket'] as $k) if (getenv('database.default.'.$k)!==false) $env['database.default.'.$k]=getenv('database.default.'.$k);
    $p=proc_open([PHP_BINARY,__DIR__.'/../tools/recover-owner.php',...$argv],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
    $out=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    return $out.'[rc='.proc_close($p).']';
};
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
if (Control::configured()!==null) verify(str_contains($out,'DELETE FROM sessions;') && str_contains($out,'UPDATE owner SET step=-1;'),'MySQL: prints the SQL for phpMyAdmin: '.$out);
else verify($db->one('SELECT count(*) n FROM sessions')['n']===0 && $db->one('SELECT step FROM owner')['step']===-1,'every session ended, step reset');
verify(!glob($root.'rate-*'),'rate-limit counters cleared');
// Password only: the authenticator seed stays.
$out=$run(escapeshellarg($root).' --yes --password-only');$again=require $root.'owner.php';
verify($again['secret']===$new['secret'] && $again['hash']!==$new['hash'] && !str_contains($out,'authenticator key'),'--password-only');
// The tool reads the API's .env (two levels above writable/cloud/), so on production it knows the console is MySQL.
$tree=sys_get_temp_dir().'/recenv'.bin2hex(random_bytes(4));
mkdir("$tree/api/writable/cloud",0700,true);
file_put_contents("$tree/api/writable/cloud/owner.php","<?php\nreturn ".var_export($auth,true).";\n");
file_put_contents("$tree/api/.env","database.default.hostname = 127.0.0.1\ndatabase.default.port = 1\n");
$clean=array_filter(getenv(),fn($k)=>!str_starts_with($k,'database.'),ARRAY_FILTER_USE_KEY);
$p=proc_open([PHP_BINARY,__DIR__.'/../tools/recover-owner.php',"$tree/api/writable/cloud/",'--yes'],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$clean);
$envOut=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);proc_close($p);
verify(str_contains($envOut,'the control database is MySQL') && str_contains($envOut,'DELETE FROM sessions;'),'MySQL from .env is recognised: '.$envOut);
foreach (["$tree/api/writable/cloud/owner.php","$tree/api/.env"] as $f) unlink($f);
foreach (glob("$tree/api/writable/cloud/*") ?: [] as $f) unlink($f);
rmdir("$tree/api/writable/cloud");rmdir("$tree/api/writable");rmdir("$tree/api");rmdir($tree);
echo "PASS break-glass owner recovery keeps the signing secret and replaces only the credentials\n";
