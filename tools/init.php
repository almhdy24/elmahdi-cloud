<?php
use App\Cloud\{Store,Fault};
use PragmaRX\Google2FA\Google2FA;

require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
umask(0077);
if (PHP_SAPI !== 'cli' || !in_array($argv[1] ?? '', ['local','production','test'], true)) exit(1);
$project=Fault::slug($argv[2]??'personal');
$name=Fault::text($argv[3]??$project,90);
// C15: CodeIgniter needs api.almhdy24.com/writable/*, which is git-ignored, so a fresh clone has none. Created first, so even a
// refused re-run repairs a clone.
foreach (['cache','logs','session','uploads','debugbar'] as $folder) {
    $path=__DIR__.'/../api.almhdy24.com/writable/'.$folder;
    if (!is_dir($path)) mkdir($path,0700,true);
}
$dir = __DIR__.'/../private/'.$argv[1];
if (file_exists($dir)) exit("Already initialized. Refusing to overwrite.\n");
mkdir($dir.'/cloud', 0700, true);
$password = bin2hex(random_bytes(16));
$secret = (new Google2FA())->generateSecretKey();
$auth = ['hash'=>\App\Cloud\Passwords::hash($password),'secret'=>$secret,'sign'=>bin2hex(random_bytes(32))];
file_put_contents($dir.'/cloud/owner.php',"<?php\nreturn ".var_export($auth,true).";\n");
file_put_contents($dir.'/LOGIN.txt', "Elmahdi Cloud — ".$argv[1]."\nOwner password\n$password\nAuthenticator setup key (TOTP, SHA1, 6 digits, 30s)\n$secret\n");
$db = Store::init($dir.'/cloud/control.sqlite','control');
(new App\Cloud\Platform($db,$auth['sign']))->install();
$id = bin2hex(random_bytes(16));
$db->query('INSERT INTO projects(id,project,env,name) VALUES(?,?,?,?)',
    [$id,$project,'prod',$name]);
Store::init($dir.'/cloud/'.$id.'.sqlite','project');
echo "Ready. Keep private/".$argv[1]."/LOGIN.txt offline.\n";
