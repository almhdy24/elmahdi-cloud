<?php
declare(strict_types=1);
// Decrypts one off-host backup file (docs/OFFSITE-BACKUP.md). The key is read from standard input, never from the command
// line (which would end up in the shell history):
//   php tools/offsite-decrypt.php shop-prod.sqlite.enc shop-prod.sqlite < backup-key.txt
if (PHP_SAPI !== 'cli' || count($argv) !== 3) { fwrite(STDERR, "usage: php tools/offsite-decrypt.php <file.enc> <output> < key-file\n"); exit(2); }
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
umask(0077);
try {
    $key = App\Cloud\Offsite::key(trim((string)fgets(STDIN)));
    App\Cloud\Offsite::decryptFile($argv[1], $argv[2], $key);
    echo "Decrypted to {$argv[2]} (".filesize($argv[2])." bytes).\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL '.($e instanceof App\Cloud\Fault ? $e->getMessage() : get_class($e))."\n");
    exit(1);
}
