# Deployment notes for `audit/fixes`

Nothing here was deployed, and nothing in this audit touched a live server. Follow the ordered plan in section 4.

## What is in dist-zip/ (zips are not committed; checksums are; rebuild with section 8)

| File | What |
|---|---|
| `api-audit-patch-<stamp>.zip` | **only the changed API files** (16), extract over the API root (`/home/almhdy24.com/api.almhdy24.com/`). It holds no secrets, no `vendor/`, no `.env`, no `owner.php`, so it can never regenerate credentials. New: `app/Cloud/AppLifecycle.php`, `ClientInfo.php`, `BackupDownload.php`, `migrations/*.sql`. Changed: `Budget.php`, `Meter.php`, `Owner.php`, `Platform.php`, `Projects.php`, `Trash.php`, `control-mysql.sql`, `platform.sql`, `Controllers/Gateway.php`. |
| `panel-audit-<stamp>.zip` | the built console, extract into the panel root. |
| `*.sha256` | checksums; verify with `sha256sum -c`. |

## One panel zip only (the phone-polish branch is already inside)

`ux/panel-mobile-polish` points at the same commit as `main` (673c5fc, checked with `git rev-parse` and `git merge-base --is-ancestor`), and `audit/fixes` was branched from it. So **there is nothing to rebase or merge**: the panel zip built from `audit/fixes` already contains the phone polish plus the audit changes. Deploy **only this one** panel zip; do not extract `panel-almhdy24-20261221-0248.zip` after it (it would replace newer files).

If you later add polish commits on a separate branch: `git switch ux/panel-mobile-polish && git rebase audit/fixes`, run the type check and UI test, rebuild one panel zip from that branch, deploy only that one.

## 1. Back up first

1. Copy the whole `writable/cloud/` folder off the host (`owner.php`, every `*.sqlite`, every `*.backup`). Console backups live in that folder, so they are not off-host until you copy them or use Activity > Backups > Download (section 7).
2. **Keep an offline copy of `writable/cloud/owner.php` and never overwrite it** (finding F-18). It holds the signing secret: replacing it silently breaks every license seat, trial claim, feedback and push link and every stored provider credential. It is a secret: not in git, not in the source archive.
3. Export the MySQL console database from Plesk. It holds keys, apps, licenses, sessions and audit and is **not** in the console backups.
4. Keep the previous panel files and `.htaccess`.
5. Once, on the phone: `sh tools/backup-source.sh` (section 7) and copy both outputs off the phone. The repository has no remote.

## 2. Migrations

- **SQLite control database:** nothing to run.
- **MySQL/MariaDB:** import **only** `app/Cloud/migrations/2026-12-21-app-lifecycle.mysql.sql` (phpMyAdmin > console database > Import). One `CREATE TABLE IF NOT EXISTS`; no DROP, TRUNCATE or data change; safe twice. You do **not** need to re-import `control-mysql.sql`. Until imported, archive actions answer 409 `schema_outdated`; everything else works.
- **Rollback:** restore every archived app first, check `SELECT COUNT(*) FROM app_lifecycle;` is 0, then run `migrations/2026-12-21-app-lifecycle.rollback.mysql.sql` by hand (never part of an import).
- Trash columns (older databases): unchanged, see `docs/DEPLOY-PLESK.md` step 3b.

## 3. Config values

None added.

## 4. Order

1. Back up (section 1).
2. `sha256sum -c api-audit-patch-*.zip.sha256 panel-audit-*.zip.sha256`.
3. Extract the API patch over the API root; keep `.env` and `writable/`; permissions as in `docs/DEPLOY-PLESK.md`.
4. MySQL only: import the migration (section 2).
5. Extract the panel zip into the panel root; hard-refresh the console.
6. Smoke tests (5), then runtime checks (6).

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

## 8. Rebuild the zips

API patch: `git diff --name-only main..audit/fixes -- api.almhdy24.com`, copy those files (paths relative to `api.almhdy24.com/`) into an empty folder and zip from inside it. Panel: `cd panel.almhdy24.com && node node_modules/vue-tsc/bin/vue-tsc.js --noEmit && NODE_OPTIONS=--max-old-space-size=1024 node node_modules/vite/bin/vite.js build --outDir <empty folder>`, zip the folder's contents. `sha256sum <zip> > <zip>.sha256`.

## 9. Rollback

Copy back the previous API files and panel files. Data is untouched; `app_lifecycle` can stay.

## 10. Public contract

Unchanged for Waraqatak 1.5.x and 1.6.x. Additions: `app_archived` (410); `dropped` in `events` only on partly refused batches; owner actions `backup-download` and `client-info`; `push-send` (new message beyond one installation) and `backup-download` need the password (`docs/API.md`).
