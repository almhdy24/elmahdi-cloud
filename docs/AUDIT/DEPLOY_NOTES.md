# Deployment notes for `audit/fixes`

Nothing here was deployed, and nothing in this audit touched a live server. Follow the ordered plan in section 4.

## What is in dist-zip/ (zips are not committed; checksums are; rebuild with section 8)

| File | What |
|---|---|
| `api-audit-patch-<stamp>.zip` | **only the changed API files** (15), extract over the API root (`/home/almhdy24.com/api.almhdy24.com/`). It holds no secrets, no `vendor/`, no `.env`, no `owner.php`, so it can never regenerate credentials. New: `app/Cloud/AppLifecycle.php`, `ClientInfo.php`, `BackupDownload.php`, `migrations/*.sql`. Changed: `Budget.php`, `Idempotency.php`, `Meter.php`, `Owner.php`, `Platform.php`, `Projects.php`, `Trash.php`, `control-mysql.sql`, `platform.sql`, `Controllers/Gateway.php`. |
| `panel-audit-<stamp>.zip` | the built console, extract into the panel root. |
| `*.sha256` | checksums; verify with `sha256sum -c`. |

## One panel zip only (the phone-polish branch is already inside)

`ux/panel-mobile-polish` points at the same commit as `main` (673c5fc, checked with `git rev-parse` and `git merge-base --is-ancestor`), and `audit/fixes` was branched from it. So **there is nothing to rebase or merge**: the panel zip built from `audit/fixes` already contains the phone polish plus the audit changes. Deploy **only this one** panel zip; do not extract `panel-almhdy24-20261221-0248.zip` after it (it would replace newer files).

If you later add polish commits on a separate branch: `git switch ux/panel-mobile-polish && git rebase audit/fixes`, run the type check and UI test, rebuild one panel zip from that branch, deploy only that one.

## Storage budget (branch `feat/storage-budget`, built on `audit/fixes`)

What it adds: a computed maximum for each app's Local file limit (and for the environment quota) instead of the fixed 20 MiB, shown in the console with its reason, a safety margin on real free disk space, and a larger SQLite data-store ceiling while it is on. It is **off by default**: until you turn it on in the console every limit is exactly what it is today. Read `docs/STORAGE_LIMITS.md` for every limit, the formula and the inconsistencies found.

Ordered steps (add them to section 4; the same zips contain the whole audit work plus this):
1. Back up as in section 1 (`owner.php` offline, `writable/cloud/`, MySQL export).
2. Extract the API patch over the API root, then import **only** `app/Cloud/migrations/2026-12-22-storage-budget.mysql.sql` in phpMyAdmin (two `CREATE TABLE IF NOT EXISTS`, safe twice, nothing is dropped or changed). SQLite control database: nothing to run. Until the import, saving the budget answers `budget_schema_outdated` and everything else works as before.
3. Extract the panel zip, hard-refresh.
4. **Your numbers to enter after deploying** (Usage and disk page): press **Measure now** once, then in "Storage budget for app files" choose **Edit storage budget**: tick "Use the storage budget", **Hosting quota = 2048** (your 2 GiB), reserved space empty (automatic) or a number you choose, share 67, safety margin 100. Save. Then raise an app's Local limit in Apps, Edit, and the maximum shown under the field explains itself.
5. With a 2 GiB quota and about 200 MiB reserved, the pool is 1238 MiB. Remember that backups are full copies of the data store (up to four are kept): if app files grow towards the pool, move large or growing files to Cloudflare R2.

Rollback: `app/Cloud/migrations/2026-12-22-storage-budget.rollback.mysql.sql` drops the two tables (apps with limits above 20 MiB fall back to 20 MiB; files stay). Turning the budget off in the console is enough in most cases.

## Sync relay (branch `feat/sync-relay`, built on `feat/storage-budget`)

Zips (checksums in `dist-zip/*.sha256`; the zips are not committed): `api-sync-patch-20261222-0350.zip` (86612 bytes, 31 files,
**cumulative over `main`**: the audit fixes, the storage budget and the sync relay, so it is correct whether the server runs `main` or
the storage-budget zips) and `panel-sync-20261222-0350.zip` (302411 bytes, the whole console). Deploy **only these two**; do not extract
the older `api-audit-patch-*` or `panel-audit-*` after them.

Ordered checklist, hosting settings, smoke checks, the steps after deploying (scope, new key, switches) and rollback:
`docs/SYNC_RELAY.md` ("Deploy checklist"). If the storage-budget zips were never deployed, also do its step 2 above (MySQL import of
`2026-12-22-storage-budget.mysql.sql`) and the app-lifecycle import in section 2. The sync relay itself needs **no** database import:
it creates `writable/cloud/sync.sqlite` on first use. Sync stays off until the owner publishes the switches.

## 1. Back up first

1. Copy the whole `writable/cloud/` folder off the host (`owner.php`, every `*.sqlite`, every `*.backup`). Console backups live in that folder, so they are not off-host until you copy them or use Activity > Backups > Download (section 7).
2. **Keep an offline copy of `writable/cloud/owner.php` and never overwrite it** (F-18). Copy it with the File Manager's download, store it where your other secrets live (not in git, not in the source archive, not in a chat). What breaks if it is replaced by a different one: it holds the signing secret `sign`, so (a) every license seat and trial claim stops matching its phone (they are HMACs made with it), (b) feedback tickets and push devices lose their link to the installation that sent them, (c) every provider credential stored in the console (FCM, Resend, R2, AI) becomes unreadable and must be typed in again. The owner password and authenticator are in the same file; if you lose only those, use `tools/recover-owner.php` (docs/RECOVERY.md), which keeps `sign`.
   The release builder no longer puts `owner.php` or `.env` in any zip: upgrades use `api.almhdy24.com-upgrade.zip` (app, system, vendor, public only), and `python3 tools/zip-guard.py <zip>` must say `GUARD OK` before you upload any zip.
3. Export the MySQL console database from Plesk. It holds keys, apps, licenses, sessions and audit and is **not** in the console backups.
4. Keep the previous panel files and `.htaccess`.
5. Once, on the phone: `sh tools/backup-source.sh` (section 7) and copy both outputs off the phone. The repository has no remote.

## 2. Migrations

- **SQLite control database:** nothing to run.
- **MySQL/MariaDB:** import **only** `app/Cloud/migrations/2026-12-21-app-lifecycle.mysql.sql` (phpMyAdmin > console database > Import). One `CREATE TABLE IF NOT EXISTS`; no DROP, TRUNCATE or data change; safe twice. You do **not** need to re-import `control-mysql.sql`. Until imported, archive actions answer 409 `schema_outdated`; everything else works.
- **Rollback:** restore every archived app first, check `SELECT COUNT(*) FROM app_lifecycle;` is 0, then run `migrations/2026-12-21-app-lifecycle.rollback.mysql.sql` by hand (never part of an import).
- Trash columns (older databases): unchanged, see `docs/DEPLOY-PLESK.md` step 3b.

## 2b. Purge records that contained the password hash (F-15)
Before this fix, owner requests that carried the password (`push-purge`) were stored with a SHA-256 over their body for 24 hours. They expire by themselves; to remove them now: SQLite control database: `php tools/purge-idempotency.php <path>/writable/cloud/`; MySQL: run `DELETE FROM idempotency WHERE scope LIKE 'owner/%';` in phpMyAdmin. Tested in `test/idempotency.php`. Afterwards change the owner password: run `php tools/recover-owner.php <path>/writable/cloud/ --yes --password-only` on the server (it keeps the signing secret, ends all sessions and prints the new password once), or use the console if you prefer. Cost of the purge: a retry of an owner action made in the last 24 hours is no longer recognised as a replay.

## 3. Config values

None added.

## 4. Order

1. Back up (section 1).
2. `sha256sum -c api-audit-patch-*.zip.sha256 panel-audit-*.zip.sha256`.
3. Extract the API patch over the API root; keep `.env` and `writable/`; permissions as in `docs/DEPLOY-PLESK.md`.
4. MySQL only: import the migration (section 2).
5. Extract the panel zip into the panel root; hard-refresh the console.
6. Purge old owner idempotency records (section 2b), then **change the owner password** (the old records hashed it, finding F-15).
7. Smoke tests (5), then runtime checks (6).

## 5. Smoke tests (test environment first)

1. `curl -s https://api.almhdy24.com/api/v1/health` answers `{"status":"online"}`.
2. Sign in. Activity > Sessions > **Check connection** answers.
3. Create a throw-away app and key in a test environment, archive it (password): the SDK gets HTTP 410 `app_archived`; restore it and the same key works.
4. Notifications > Push: "All devices" or "A topic" now asks for the owner password at **Send now**; "One installation" does not. Nothing is sent unless FCM is configured.
5. Activity > Backups: Create backup, then **Download** (password). A `.sqlite` arrives; `sha256sum` equals the digest in the list; the audit log shows "Download backup".
6. Published Waraqatak: feedback, announcements, licence check unchanged.

## 6. What only the real server can answer

- **Does PHP see the real client address? (F-03).** Activity > Sessions > Check connection, from Wi-Fi and again from mobile data. The address used for limits must differ between the two and must not be private (10.x, 172.16-31.x, 192.168.x, 127.x). Verdict `direct` or `proxy_headers_present` with a public address is good. Verdict `shared_address_likely`, or the same address on both networks, means every visitor shares one rate-limit bucket. Fix, in order: (1) Plesk > api.almhdy24.com > Apache & nginx Settings: enable `mod_remoteip` so Apache sets `REMOTE_ADDR` from `X-Forwarded-For` for the trusted proxy; (2) only if that is impossible, set `Config\App::$proxyIPs = ['<proxy ip>' => 'X-Forwarded-For']` and redeploy `App.php`. Re-run the check. The screen shows the address, proxy header **names** (never values, cookies or keys), trusted proxies, and the bucket key `owner|<your address>` with its usage this minute.
- **Web exposure.** From outside, each must answer 403/404: `/.env`, `/.user.ini`, `/writable/`, `/writable/cloud/control.sqlite`, `/writable/cloud/owner.php`, `/app/Config/App.php`, `/vendor/autoload.php`, `/composer.json`, `/composer.lock`, `/docs/`, `/private/`, any `*.backup` and `*.log`. Commands: `docs/DEPLOY-PLESK.md` section 5. Confirm the **document root is `.../api.almhdy24.com/public`**, and that "Serve static files directly by nginx" is off (otherwise nginx may answer without reading `.htaccess`). Same for the panel root (`dist-zip/DEPLOY.md`).
- `display_errors` off on the live PHP: Overview > Health reports `display_errors_on` if not.
- `fix/gateway-cors` is not in this build: run `docs/CORS_TEST_PLAN.md` before ever deploying it.

## 7. Backups and the source safety net

- **Download:** Activity > Backups > Download (password, audited as `backup-download`, SHA-256 verified in the browser). Data store only; export MySQL separately. To restore a downloaded file, put it back next to the data files under the backup name and use Restore with its digest, environment paused (see `docs/DEPLOY-PLESK.md`).
- **Manual fallback:** Plesk File Manager > `writable/cloud/` > download `*.backup`; compare `sha256sum` with the digest in Activity.
- **Source archive:** `sh tools/backup-source.sh [folder]` writes `<repo>-<UTC stamp>.tar.gz`, its `.sha256`, and a git bundle of all branches to `../elmahdi-source-backups`. It excludes `.env*`, `private/`, `writable/`, SQLite and backup files, keys, keystores, `vendor`, `node_modules`, `dist`, zips and logs, and deletes the archive if any such path slipped in. Restore history with `git clone <file>.bundle restored`.

## 7b. File permissions (panel and API)
The first audit zips were built with files at 600 and folders at 700 (the phone's umask 077). Plesk extracts with the stored modes, so the web server user could not read the panel. The zips are now built with **files 644 and folders 755**, and `tools/zip-guard.py` fails any zip whose files or folders are not world-readable (`test/zip-guard.py` covers it). If panel files already on the server are unreadable (blank page, 403 on `assets/`): Plesk File Manager > select the panel folder > Change Permissions, or a Scheduled Task: `cd /home/almhdy24.com/panel.almhdy24.com && find . -type d -exec chmod 755 {} + && find . -type f -exec chmod 644 {} +`. For the API root use the one-liner in `docs/DEPLOY-PLESK.md` section 3 (writable/ stays 750/640, `.env` 600).

## 8. Rebuild the zips

API patch: `git diff --name-only main..audit/fixes -- api.almhdy24.com`, copy those files (paths relative to `api.almhdy24.com/`) into an empty folder and zip from inside it. Before zipping set the modes: `find <folder> -type d -exec chmod 755 {} +; find <folder> -type f -exec chmod 644 {} +`, then `python3 tools/zip-guard.py <zip>`. Panel: `cd panel.almhdy24.com && node node_modules/vue-tsc/bin/vue-tsc.js --noEmit && NODE_OPTIONS=--max-old-space-size=1024 node node_modules/vite/bin/vite.js build --outDir <empty folder>`, zip the folder's contents. `sha256sum <zip> > <zip>.sha256`.

## 8b. Locked out or lost the password or authenticator
`docs/RECOVERY.md`: wait one minute; delete `writable/cloud/rate-*` if an attack goes on; `tools/recover-owner.php <writable/cloud/> --yes` gives a new password and authenticator key without touching the signing secret. Sign-in is rate limited per address and only slowed (never blocked) by the shared counter (F-12).

## 9. Rollback

Copy back the previous API files and panel files. Data is untouched; `app_lifecycle` can stay.

## 10. Public contract

Unchanged for Waraqatak 1.5.x and 1.6.x. Additions: `app_archived` (410); `dropped` in `events` only on partly refused batches; owner actions `backup-download` and `client-info`; `push-send` (new message beyond one installation) and `backup-download` need the password (`docs/API.md`).
