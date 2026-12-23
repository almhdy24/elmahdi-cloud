<?php
declare(strict_types=1);
use App\Cloud\{Store,Platform,Meter,MysqlStore,Fault};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI !== 'cli') exit;
$path = sys_get_temp_dir().'/meter-'.bin2hex(random_bytes(8));
$db = Store::init($path,'control');
(new Platform($db,'test'))->install();
unset($db);
$children = [];
for ($i=0; $i<4; $i++) {
    $pid = pcntl_fork();
    if ($pid < 0) throw new RuntimeException('fork failed');
    if (!$pid) {
        $db = new Store($path);
        $meter = new Meter($db,['pid'=>'project','slug'=>'app','ai_budget'=>70]);
        while (!file_exists($path.'.go')) usleep(1000);
        $accepted = 0;
        for ($j=0; $j<8; $j++) {
            try {
                $meter->reserve('ai',20,10,'model');
                $accepted++;
            } catch (Fault $e) {
                if ($e->getMessage() !== 'ai_budget') throw $e;
            }
        }
        exit(10+$accepted);
    }
    $children[] = $pid;
}
touch($path.'.go');
$total = 0;
foreach ($children as $pid) {
    pcntl_waitpid($pid,$status);
    $n = pcntl_wexitstatus($status)-10;
    if (!pcntl_wifexited($status) || $n<0 || $n>8) throw new RuntimeException('child failed');
    $total += $n;
}
$db = new Store($path);
if ($total !== 7 || $db->one('SELECT count(*) n FROM usage_daily WHERE count=7 AND cost=70')['n'] !== 2)
    throw new RuntimeException('quota mismatch');
unset($db);
unlink($path);
unlink($path.'.go');
if (MysqlStore::meterLock('p','a') === MysqlStore::meterLock('p','b')) throw new RuntimeException('shared lock');
echo "Concurrent AI reservations and scoped locks passed\n";
