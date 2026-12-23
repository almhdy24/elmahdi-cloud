<?php
declare(strict_types=1);
// C14: one person must not be able to block password-reset mail for everyone. Limits are per email, per client address and per app.
use App\Cloud\Fault;
use App\Controllers\Gateway;
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function code(callable $f):string { try { $f(); return 'ok'; } catch (Fault $e) { return $e->getMessage(); } }
$root=sys_get_temp_dir().'/mb'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
try {
    // One address asking for many different accounts is stopped after 6.
    $codes=[];
    for ($i=0;$i<8;$i++) $codes[]=code(fn()=>Gateway::mailBudget($root,'198.51.100.1','p/shop','u'.$i.'@x.test'));
    verify(array_count_values($codes)===['ok'=>6,'too_many'=>2],'per address: 6 a minute '.json_encode($codes));
    // Other people (other addresses) can still reset in the same minute, in the same app and in another one.
    for ($i=0;$i<20;$i++) verify(code(fn()=>Gateway::mailBudget($root,'203.0.113.'.$i,'p/shop','v'.$i.'@x.test'))==='ok','other people are not blocked ('.$i.')');
    verify(code(fn()=>Gateway::mailBudget($root,'203.0.113.200','p/other','w@x.test'))==='ok','another app is not blocked');
    // The same email at most twice a minute.
    verify(code(fn()=>Gateway::mailBudget($root,'192.0.2.1','p/shop','same@x.test'))==='ok' && code(fn()=>Gateway::mailBudget($root,'192.0.2.2','p/shop','same@x.test'))==='ok'
        && code(fn()=>Gateway::mailBudget($root,'192.0.2.3','p/shop','same@x.test'))==='too_many','per email: 2 a minute');
    // An app has a ceiling of its own (60 a minute), which does not touch other apps.
    $n=0;
    for ($i=0;$i<70;$i++) if (code(fn()=>Gateway::mailBudget($root,'10.0.'.intdiv($i,200).'.'.($i%200),'p/busy','z'.$i.'@x.test'))==='ok') $n++;
    verify($n===60,'per app: 60 a minute ('.$n.')');
    verify(code(fn()=>Gateway::mailBudget($root,'10.9.9.9','p/shop','late@x.test'))==='ok','a busy app does not block another');
    $src=file_get_contents(__DIR__.'/../api.almhdy24.com/app/Controllers/Gateway.php');
    verify(!str_contains($src,"'mail-total','all'") && str_contains($src,'self::mailBudget($this->projects->root,$this->request->getIPAddress()'),'the gateway uses it; no platform-wide bucket left');
    echo "PASS mail budget: per email 2, per address 6, per app 60 a minute; nobody can block resets for everyone\n";
} finally {
    array_map('unlink',glob($root.'*'));rmdir($root);
}
