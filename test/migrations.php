<?php
declare(strict_types=1);
// The MySQL migration files must stay additive, must match the table in control-mysql.sql, and the rollback must touch only its own table.
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
$dir=__DIR__.'/../api.almhdy24.com/app/Cloud/';
$strip=fn(string $s)=>trim(preg_replace('/^\s*--.*$/m','',$s));
$up=$strip(file_get_contents($dir.'migrations/2026-12-21-app-lifecycle.mysql.sql'));
$down=$strip(file_get_contents($dir.'migrations/2026-12-21-app-lifecycle.rollback.mysql.sql'));
$statements=array_values(array_filter(array_map('trim',explode(';',$up))));
verify(count($statements)===1,'one statement');
verify(preg_match('/^CREATE TABLE IF NOT EXISTS app_lifecycle\b/',$statements[0])===1,'create if not exists');
verify(!preg_match('/\b(DROP|TRUNCATE|DELETE|UPDATE|INSERT|REPLACE|ALTER|RENAME|GRANT)\b/i',$up),'additive only');
$full=file_get_contents($dir.'control-mysql.sql');
verify(preg_match('/CREATE TABLE IF NOT EXISTS app_lifecycle \(.*?\) ENGINE=InnoDB[^;]*;/s',$full,$m)===1,'table in schema');
$norm=fn(string $s)=>preg_replace('/\s+/',' ',rtrim(trim($s),';'));
verify($norm($m[0])===$norm($statements[0]),'migration equals the schema file');
verify($norm($down)==='DROP TABLE IF EXISTS app_lifecycle','rollback drops only app_lifecycle');
// The SQLite definition used by the code has the same columns.
preg_match('/CREATE TABLE IF NOT EXISTS app_lifecycle\((.*?),PRIMARY KEY/s',file_get_contents($dir.'../Cloud/AppLifecycle.php'),$s);
foreach (['pid','slug','state','changed','purge_after','revoked_keys','was_enabled'] as $col) verify(str_contains($up,$col) && str_contains($s[1] ?? '',$col),'column '.$col);
// Storage budget migration (2026-12-22): two additive tables, equal to the schema file, rollback limited to them.
$up2=$strip(file_get_contents($dir.'migrations/2026-12-22-storage-budget.mysql.sql'));
$down2=$strip(file_get_contents($dir.'migrations/2026-12-22-storage-budget.rollback.mysql.sql'));
$st=array_values(array_filter(array_map('trim',explode(';',$up2))));
verify(count($st)===2 && !preg_match('/\b(DROP|TRUNCATE|DELETE|UPDATE|INSERT|REPLACE|ALTER|RENAME|GRANT)\b/i',$up2),'budget migration: two statements, additive');
foreach ($st as $i=>$one) {
    preg_match('/CREATE TABLE IF NOT EXISTS (\w+)/',$one,$mm);
    verify(preg_match('/CREATE TABLE IF NOT EXISTS '.$mm[1].' \(.*?\) ENGINE=InnoDB[^;]*;/s',$full,$m2)===1 && $norm($m2[0])===$norm($one),'budget table '.$mm[1].' equals the schema file');
}
verify(preg_match_all('/DROP TABLE IF EXISTS (\w+)/',$down2,$dm) && $dm[1]===['app_local_limit','storage_budget'] && !preg_match('/\b(DELETE|TRUNCATE|ALTER)\b/i',$down2),'budget rollback drops only its two tables');
// Key labels migration (2026-12-23, D10): one additive table, equal to the schema file and to the SQLite definition in KeyMeta.php.
$up3=$strip(file_get_contents($dir.'migrations/2026-12-23-key-meta.mysql.sql'));
$down3=$strip(file_get_contents($dir.'migrations/2026-12-23-key-meta.rollback.mysql.sql'));
$st3=array_values(array_filter(array_map('trim',explode(';',$up3))));
verify(count($st3)===1 && preg_match('/^CREATE TABLE IF NOT EXISTS key_meta\b/',$st3[0]) && !preg_match('/\b(DROP|TRUNCATE|DELETE|UPDATE|INSERT|REPLACE|ALTER|RENAME|GRANT)\b/i',$up3),'key_meta migration: one additive statement');
verify(preg_match('/CREATE TABLE IF NOT EXISTS key_meta \(.*?\) ENGINE=InnoDB[^;]*;/s',$full,$m3)===1 && $norm($m3[0])===$norm($st3[0]),'key_meta equals the schema file');
verify($norm($down3)==='DROP TABLE IF EXISTS key_meta','key_meta rollback drops only key_meta');
$code=file_get_contents($dir.'KeyMeta.php');
foreach (['kid','label','last_used'] as $col) verify(str_contains($st3[0],$col) && str_contains($code,$col),'key_meta column '.$col);
// Event insights migration (2026-12-23, D5 to D8): six additive tables, each equal to the schema file; rollback drops only them.
$up4=$strip(file_get_contents($dir.'migrations/2026-12-23-event-insights.mysql.sql'));
$down4=$strip(file_get_contents($dir.'migrations/2026-12-23-event-insights.rollback.mysql.sql'));
$st4=array_values(array_filter(array_map('trim',explode(';',$up4))));
verify(count($st4)===6 && !preg_match('/\b(DROP|TRUNCATE|DELETE|UPDATE|INSERT|REPLACE|ALTER|RENAME|GRANT)\b/i',$up4),'event insights: six additive statements');
$made=[];
foreach ($st4 as $one) {
    preg_match('/CREATE TABLE IF NOT EXISTS (\w+)/',$one,$mm);$made[]=$mm[1];
    verify(preg_match('/CREATE TABLE IF NOT EXISTS '.$mm[1].' \(.*?\) ENGINE=InnoDB[^;]*;/s',$full,$m4)===1 && $norm($m4[0])===$norm($one),'event table '.$mm[1].' equals the schema file');
}
sort($made);$code=App\Cloud\EventInsights::TABLES;sort($code);
verify($made===$code,'the migration creates exactly the tables the code uses');
verify(preg_match_all('/DROP TABLE IF EXISTS (\w+)/',$down4,$dm4)===6 && !array_diff($dm4[1],$code) && !preg_match('/\b(DELETE|TRUNCATE|ALTER)\b/i',$down4),'event rollback drops only its tables');
// Owner alerts migration (2026-12-23): one additive table, equal to the schema file and the SQLite definition.
$up5=$strip(file_get_contents($dir.'migrations/2026-12-23-owner-alerts.mysql.sql'));
$st5=array_values(array_filter(array_map('trim',explode(';',$up5))));
verify(count($st5)===1 && preg_match('/^CREATE TABLE IF NOT EXISTS owner_alerts\b/',$st5[0]) && !preg_match('/\b(DROP|TRUNCATE|DELETE|UPDATE|INSERT|REPLACE|ALTER|RENAME|GRANT)\b/i',$up5),'owner_alerts: one additive statement');
verify(preg_match('/CREATE TABLE IF NOT EXISTS owner_alerts \(.*?\) ENGINE=InnoDB[^;]*;/s',$full,$m5)===1 && $norm($m5[0])===$norm($st5[0]),'owner_alerts equals the schema file');
verify($norm($strip(file_get_contents($dir.'migrations/2026-12-23-owner-alerts.rollback.mysql.sql')))==='DROP TABLE IF EXISTS owner_alerts','owner_alerts rollback');
foreach (['name','value','created'] as $col) verify(str_contains(file_get_contents($dir.'OwnerAlerts.php'),$col),'owner_alerts column '.$col);
echo "PASS migrations are additive, match control-mysql.sql, rollback is limited\n";
