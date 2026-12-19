<?php
// Interactive terminal only. Never serve this folder.
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
$dir = __DIR__.'/../private/local';
$otp = new PragmaRX\Google2FA\Google2FA();
$secret = (require $dir.'/cloud/owner.php')['secret'];
echo "http://127.0.0.1:8787/\nPassword: ".trim(file($dir.'/LOGIN.txt')[2])."\n";
while (true) {
    echo "\rCode: ".$otp->getCurrentOtp($secret)." (".str_pad((string)(30-time()%30),2,' ',STR_PAD_LEFT)."s)  Ctrl+C to close  ";
    sleep(1);
}
