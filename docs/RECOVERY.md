# Owner recovery (break-glass)

Nothing here weakens the sign-in: every step needs access to the server's files, which already is full control.

## 1. "Too many requests" at sign-in
- Each address may try 10 times a minute; a flooding address is refused on its own. A shared counter only **slows** sign-ins (up to 2 seconds each) above 30 a minute and refuses only above 600 a minute (a flood from dozens of addresses). Counters last one minute.
- Wait a minute. If an attack continues, delete the `rate-*` files in `writable/cloud/` (Plesk File Manager); this clears every counter and touches no data.

## 2. Lost password or lost authenticator (or a stolen session you want gone)
Run on the server (Plesk Scheduled Task "Run a PHP script", or SSH), from the repository's tools folder or a copy of `tools/recover-owner.php` next to the `vendor/` folder of the API:

```
php tools/recover-owner.php /home/almhdy24.com/api.almhdy24.com/writable/cloud/ --yes
```
`--password-only` or `--totp-only` change just one of them. The script keeps the signing secret, so license seats, trials, feedback and push links and provider credentials keep working. It ends every owner session, clears the counters, and prints the new password and authenticator key **once** (write them down; nothing else stores them). On MySQL it prints the one SQL line to run for the sessions (`DELETE FROM sessions; UPDATE owner SET step=-1;`).
Do **not** use a new release's `owner.php` for this: it carries a new signing secret (finding F-18).

## 3. If `owner.php` is lost
Restore your offline copy. Without it there is no recovery of the signing secret: licenses, trials and stored provider credentials would have to be re-created.

## Tests
`php test/recover-owner.php`, `php test/budget.php`.
