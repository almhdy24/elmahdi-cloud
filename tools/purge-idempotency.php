<?php
declare(strict_types=1);
// One-time clean-up after deploying audit fix F-15 (docs/AUDIT/DEPLOY_NOTES.md): deletes the owner-scope idempotency records stored by the old
// code, whose hashes contained the owner password. SQLite control database:  php tools/purge-idempotency.php <writable/cloud/>
// MySQL control database: run this in phpMyAdmin instead:  DELETE FROM idempotency WHERE scope LIKE 'owner/%';
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI !== 'cli') exit(1);
$root = rtrim($argv[1] ?? '', '/').'/';
if ($root === '/' || !is_file($root.'control.sqlite')) { fwrite(STDERR, "Give the writable/cloud/ folder of a SQLite control database. For MySQL run the SQL shown at the top of this file.\n"); exit(1); }
echo "Removed ".App\Cloud\Idempotency::purgeOwner(App\Cloud\Control::open($root))." owner idempotency records.\n";
