# Off-host backups (encrypted, Cloudflare R2)

Today every backup lives on the same HelioHost disk as the data. `offsite-backup.php` copies everything needed for a full
restore to an R2 bucket once a day, **encrypted on the server** with a key that exists only in the private `.env` and in
your own offline copy. R2 (and anyone with access to the bucket) only ever sees unreadable files.

## What is copied

- every SQLite file under `writable/cloud/`: the console database when it is SQLite, every project store, every app store
  (users, documents, Local files, app backups) and the sync relay database, each copied consistently with `VACUUM INTO`;
- the MySQL console database when `.env` configures one, exported as JSON lines (`console-mysql.jsonl`, one
  `{"table":..,"row":{..}}` per row, every table of `app/Cloud/control-mysql.sql`);
- `owner.php` (owner sign-in hash, TOTP secret and the signing secret that decrypts provider credentials);
- a manifest with the name, size and SHA-256 of every plaintext file.

Never copied: `.env` (it holds the backup key and the R2 credentials), logs, R2 objects of the apps (they already live in R2).

Files go to `offsite/<YYYY-MM-DD>/<name>.enc`. Days older than 14 are deleted by the next run.

## Setup (once)

1. **Key.** On your own device: `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'`. Keep this line offline (a password
   manager and a paper copy). Without it the backups cannot be read by anyone, including you.
2. **Bucket.** In Cloudflare, create a private R2 bucket only for these backups (for example `elmahdi-offsite`). Create an
   R2 API token with *Object Read & Write* on that bucket only. Note the account ID (32 hex characters), the access key ID
   and the secret.
3. **`.env`** in the private API root (Plesk File Manager), next to the existing settings:

   ```
   backup.key = <the base64 key>
   backup.r2.account = <account id>
   backup.r2.bucket = elmahdi-offsite
   backup.r2.key = <access key id>
   backup.r2.secret = <secret access key>
   ```
4. **Schedule.** Plesk, Websites & Domains, api.almhdy24.com, Scheduled Tasks, Add Task: *Run a PHP script*, script
   `/home/almhdy24.com/api.almhdy24.com/offsite-backup.php`, the PHP version of the API domain, daily (for example 03:30),
   notify on errors. Run it once with **Run Now**: the output lists the day, the number of files and the bytes uploaded,
   or one `FAIL` line saying what is wrong (it never prints the key or the R2 secret).

## Offline restore drill

Download one complete day into an otherwise empty directory. Keep the base64 key file outside it and out of version control. On an isolated machine with PHP CLI, PDO SQLite and OpenSSL, allow temporary disk space for the full plaintext set and run from the repository root.

```sh
php tools/offsite-restore-drill.php /path/to/downloaded-day < /path/to/key.txt
```

The tool decrypts into a private temporary directory, requires the manifest, owner file and console export or database, checks the exact inventory, byte lengths and SHA-256 digests, and runs `PRAGMA integrity_check` on every SQLite store. It rejects symlinks, extra files and mixed or incomplete sets. It deletes its temporary copies on normal success or failure. After an interrupted run, check the system temporary directory for leftover `ec-offsite-drill-*` folders.

Exit 0 prints PASS with payload and SQLite counts. Exit 1 prints FAIL with the stage and counts. Exit 2 indicates incorrect command usage. No key, file contents or database errors are printed. A pass verifies the downloaded files against the manifest. It cannot detect data omitted before manifest creation. Rehearse the MySQL JSONL import and application checks separately in a disposable environment.

## Restore

1. Download the files of the day you need from the bucket (Cloudflare dashboard, or any S3 tool).
2. On your own machine, from the project: `php tools/offsite-decrypt.php control.sqlite.enc control.sqlite < key.txt`
   (the key is read from standard input, never from the command line). A changed, truncated or reordered file is refused
   (`backup_corrupt`) and nothing is written.
3. Check each file against `manifest.json` (decrypt `manifest.json.enc` the same way; compare the SHA-256).
4. Put the files back as for any restore (writes stopped, files under `writable/cloud/` with 0600, `owner.php` included).
   For a MySQL console, import `console-mysql.jsonl` into a database created from `control-mysql.sql` (each line names its
   table and row).

## Format

"ECB1": a 20-byte header (magic, chunk size, random base nonce), then 1 MiB chunks encrypted with AES-256-GCM. The chunk
number and a last-chunk flag are authenticated, so swapping, dropping or cutting chunks is detected. See `app/Cloud/Offsite.php`
and `test/offsite.php`, `test/offsite-script.php`.
