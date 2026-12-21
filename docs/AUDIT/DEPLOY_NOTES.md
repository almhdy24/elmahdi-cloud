# Deployment notes for `audit/fixes`

Nothing here was deployed. The branch changes the API in 7 files and the console in 3 source files (listed in `git diff --stat main..audit/fixes`).

## What is in dist-zip/ (not committed, rebuild with the commands below)

| File | What |
|---|---|
| `api-audit-patch-<stamp>.zip` | **only the changed API files**, extract over the API root (`/home/almhdy24.com/api.almhdy24.com/`). It holds no secrets, no `vendor/`, no `.env`, no `owner.php`, so it never regenerates credentials. Files: `app/Cloud/AppLifecycle.php` (new), `Meter.php`, `Owner.php`, `Platform.php`, `Projects.php`, `control-mysql.sql`, `platform.sql`. |
| `panel-audit-<stamp>.zip` | the built console (44 files, no source maps), extract into the panel root. |
| `*.sha256` | checksums; verify with `sha256sum -c`. |

Build again: `cd panel.almhdy24.com && node node_modules/vue-tsc/bin/vue-tsc.js --noEmit && NODE_OPTIONS=--max-old-space-size=1024 node node_modules/vite/bin/vite.js build --outDir /tmp/audit-panel`, then zip the folder's contents; the API patch is `git diff --name-only main..audit/fixes -- api.almhdy24.com` zipped relative to `api.almhdy24.com/`.

**Overlap warning:** the panel zip is built from `main` plus this branch. The branch `ux/panel-mobile-polish` (Codex's phone polish, its own zip `panel-almhdy24-20261221-0248.zip`) is not in it. Deploy one panel zip at a time; the later one replaces the earlier. Merge both branches first if you want both sets of changes in one build.

## 1. Back up first

1. Copy the whole `writable/cloud/` folder off the host (control database, `owner.php`, every `*.sqlite`, `*.backup`). Backups made in the console live in that same folder (finding F-11), so they do not count as off-host.
2. MySQL control database: export it from Plesk (phpMyAdmin or `mysqldump`) before importing anything.
3. Keep the previous panel files and `.htaccess`.

## 2. Migrations

- **SQLite control database:** none to run. The new table `app_lifecycle` is created the first time an archive action is used (`AppLifecycle::install`).
- **MySQL/MariaDB control database:** re-import `app/Cloud/control-mysql.sql` once (it is additive and re-importable; it only adds `app_lifecycle`). Until then an archive call answers 409 `schema_outdated` and nothing else is affected.
- Rollback of the table: not needed. Drop `app_lifecycle` only when no app is archived or pending deletion (restore them first).

## 3. Config values

None added.

## 4. Order

1. Back up (step 1). 2. Extract `api-audit-patch` over the API root. 3. MySQL only: import `control-mysql.sql`. 4. Extract the panel zip. 5. Hard-refresh the console.

## 5. Smoke tests (in a test environment, never on production data first)

1. `curl -s https://api.almhdy24.com/api/v1/health` answers `{"status":"online"}`.
2. Sign in to the console. Apps shows the list with Edit, Archive and SDK setup for each app.
3. In a **test** environment create a throw-away app and a key. Archive it (password required). The status shows Archived and the key is revoked. An SDK call with that App ID answers HTTP 410 `app_archived`. Restore it; the same key works again.
4. Archive again, Delete… (type the App ID). Status shows Deletion pending. The Erase button appears only after 7 days; do not wait: the automated test `php test/app-lifecycle.php` covers the erase.
5. From a phone with the published Waraqatak: send feedback, open Announcements (replies), activate or check the licence. All use the unchanged contract.
6. Events: `curl` a batch of 25 names to `/events` with a public key of a test app: `accepted` is 25. A batch beyond the 40-name day returns `accepted` below 25 and `dropped`.

## 6. Runtime checks the code cannot answer

- **F-03:** from two different networks (phone data and Wi-Fi) call a rate-limited route and compare; if every client counts together, set Plesk's `mod_remoteip` / nginx real-IP so PHP sees the real address. Do not trust `X-Forwarded-For` blindly.
- `fix/gateway-cors` (not in this build): run `docs/CORS_TEST_PLAN.md` before deploying it.
- `public/.user.ini` `display_errors=0` is effective on the live PHP (see `docs/DEPLOY-PLESK.md`).

## 7. Rollback

Restore the previous API files (extract the previous release over the API root, or copy back the seven files) and the previous panel files. Data is untouched by this change; archived apps simply stay disabled with revoked keys until restored.

## 8. Public contract

Unchanged for Waraqatak 1.5.x and 1.6.x: no route, field or status code that those versions use was changed. Additions: `app_archived` (410) for archived apps only, and `dropped` in the `events` answer only when a batch is partly refused. `test/feedback.php`, `push.php`, `trial.php`, `licenses-admin.php`, `meter.php` and `race.php` pass.
