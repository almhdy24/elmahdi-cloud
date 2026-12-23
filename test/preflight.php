<?php
declare(strict_types=1);
// A6: preflight.php must be able to pass on production, where the console database is MySQL. Checks the schema comparison,
// the SQLite path, and the MySQL path against a closed port (no server needed): it must fail cleanly and print no credentials.
use App\Cloud\{Control,Passwords,Projects,SchemaCheck};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$api=realpath(__DIR__.'/../api.almhdy24.com');
// 1. The schema file parses, and it includes every table the migrations create (the file is the full current schema).
$expected=SchemaCheck::expected(file_get_contents($api.'/app/Cloud/control-mysql.sql'));
verify(count($expected)===52 && isset($expected['key_meta']) && in_array('trashed_at',$expected['projects'],true) && $expected['keys']===['id','pid','digest','scopes','kind','created','revoked'],'schema parsed');
foreach (glob($api.'/app/Cloud/migrations/*.mysql.sql') as $m) {
    if (str_contains($m,'rollback')) continue;
    foreach (SchemaCheck::expected(file_get_contents($m)) as $t=>$cols) {
        verify(isset($expected[$t]) && !array_diff($cols,$expected[$t]),basename($m).' table '.$t.' is in control-mysql.sql');
    }
}
// 2. A forgotten migration or ALTER shows up by name.
$actual=$expected;
unset($actual['storage_budget']);
$actual['projects']=array_values(array_diff($actual['projects'],['trashed_at']));
$actual=array_change_key_case($actual,CASE_UPPER);   // MySQL may report names in another case
verify(SchemaCheck::missing($expected,$actual)===['projects.trashed_at','storage_budget'],'missing table and column named: '.json_encode(SchemaCheck::missing($expected,$actual)));
verify(SchemaCheck::missing($expected,$expected)===[],'nothing missing');
// 3 and 4 run preflight.php on a throw-away copy of the API tree.
$tmp=sys_get_temp_dir().'/pref'.bin2hex(random_bytes(4));
$tree=$tmp.'/api';
$copy=function (string $from,string $to) use (&$copy) {
    mkdir($to,0700,true);
    foreach (scandir($from) as $f) {
        if ($f==='.' || $f==='..' || in_array($f,['vendor','writable','.git'],true)) continue;
        is_dir("$from/$f") ? $copy("$from/$f","$to/$f") : copy("$from/$f","$to/$f");
    }
};
try {
    $copy($api,$tree);
    symlink($api.'/vendor',$tree.'/vendor');
    foreach (['cache','logs','session','uploads','cloud'] as $d) mkdir("$tree/writable/$d",0700,true);
    $root="$tree/writable/cloud/";
    file_put_contents($root.'owner.php',"<?php\nreturn ".var_export(['hash'=>Passwords::hash('pw'),'secret'=>'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP','sign'=>bin2hex(random_bytes(32))],true).";\n");
    chmod($root.'owner.php',0600);
    $run=function () use ($tree): array {
        $p=proc_open([PHP_BINARY,$tree.'/preflight.php'],[1=>['pipe','w'],2=>['pipe','w']],$pipes,$tree,['PATH'=>getenv('PATH')]);
        $out=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        return [proc_close($p),$out];
    };
    // 3. SQLite console (local preview, tests): unchanged, every line passes.
    // A SQLite console even when CI configures MySQL for this process (the child below gets a clean environment).
    $hidden=[];
    foreach (['database.default.hostname','database.default.database','database.default.username','database.default.password','database.default.port','database.default.socket'] as $k) {
        $hidden[$k]=getenv($k);putenv($k);unset($_ENV[$k],$_SERVER[$k]);
    }
    $control=Control::init($root.'control.sqlite');
    (new Projects($control,$root))->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
    unset($control);
    foreach ($hidden as $k=>$v) if ($v!==false) { putenv("$k=$v");$_ENV[$k]=$v; }
    [$code,$out]=$run();
    verify($code===0 && !str_contains($out,'FAIL') && str_contains($out,'PASS owner and registry present'),"SQLite preflight passes:\n".$out);
    // 4. MySQL console from .env, no control.sqlite: it gets past "owner and registry present" and checks the connection.
    unlink($root.'control.sqlite');
    file_put_contents("$tree/.env","database.default.hostname = 127.0.0.1\ndatabase.default.port = 1\ndatabase.default.database = cloud_db_name\ndatabase.default.username = secret_user_name\ndatabase.default.password = secret-pass-word\n");
    [$code,$out]=$run();
    verify(str_contains($out,'PASS owner present') && !str_contains($out,'registry present'),"MySQL mode does not ask for control.sqlite:\n".$out);
    verify($code===1 && str_contains($out,'FAIL MySQL console connection'),"a refused connection fails:\n".$out);
    foreach (['secret_user_name','secret-pass-word','cloud_db_name'] as $secret) verify(!str_contains($out,$secret),'no credential printed: '.$secret);
    echo "PASS preflight: MySQL schema compared with control-mysql.sql, SQLite path unchanged, MySQL connection checked without printing credentials\n";
} finally {
    $rm=function (string $d) use (&$rm) { foreach (scandir($d) as $f) { if ($f==='.'||$f==='..') continue; $p="$d/$f"; is_dir($p)&&!is_link($p) ? $rm($p) : unlink($p); } rmdir($d); };
    if (is_dir($tmp)) $rm($tmp);
}
