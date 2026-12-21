# Progress log

Resume here after an interruption. Branch `audit/fixes` (worktree `../elmahdi-fresh-audit`, based on `main`).
This repository has **no `origin` remote**, so the branch could not be pushed; it exists locally only.

## Done

- Phase 0: `00-architecture.md` (routes, auth, storage, jobs, providers) from the code read so far.
- Phase 1: `COVERAGE.md` generated for all 244 in-scope files; **17 reviewed in full, 17 partial, 210 not started**.
- Phase 2: `FINDINGS.md`: 1 High (fixed), 4 Medium, 6 Low, 6 Info.
- Phase 3 fixes (one commit each, all with tests):
  1. F-01 app lifecycle (API, console, `test/app-lifecycle.php`, `APP_LIFECYCLE.md`).
  2. F-02 event batches keep their valid names (`test/meter.php`).
- Phase 4: all `test/*.php` pass; console type check passes; `node test/ui/run.mjs` 2914 checks, 0 failures.
- Phase 5: `DEPLOY_NOTES.md`; zips built under `dist-zip/` (git-ignored) with sha256 files.

## Next, in this order

1. Read in full: `Licensing.php`, `LicenseAdmin.php`, `Feedback.php`, `FeedbackAdmin.php`, `Objects.php`, `TransactionalMail.php`, `ResendWebhook.php`, `AppBackup.php`, `Trash.php`, `Crashes.php`, `Analytics.php`, `Flags.php`, `Ai.php`, `SqliteDatabase.php`, `Store.php`, `MysqlStore.php`, `Control.php`, `Idempotency.php`, `Health.php`, `Disk*.php`, `Push.php`, `PushAdmin.php` (rest), `StoragePolicy.php`, `Trials.php`.
2. Then `Config/*.php` (CSP, Cookie, Cors, Security, Filters), `public/.htaccess`/`.user.ini`, `tools/*`.
3. Then the console: `api.ts`, `Shell.vue`, `Dialog.vue`, every page; `sdk/`; `license-admin/src`.
4. Fix F-04 (per-app FCM credentials), F-07 (password for `push-send` to everyone), F-11 (backup download), F-10.
5. Run `composer audit` and `npm audit` where the network allows.
