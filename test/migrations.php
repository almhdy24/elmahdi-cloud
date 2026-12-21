<?php
declare(strict_types=1);
// The MySQL migration files must stay additive, must match the table in control-mysql.sql, and the rollback must touch only its own table.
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
echo "PASS migrations are additive, match control-mysql.sql, rollback is limited\n";
