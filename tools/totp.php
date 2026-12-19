<?php
// Prints the current TOTP code for the secret in $TOTP_SECRET (used by the release smoke test).
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
$secret=getenv('TOTP_SECRET');
if(!is_string($secret)||$secret==='') exit(1);
echo (new PragmaRX\Google2FA\Google2FA())->getCurrentOtp($secret),"\n";
