# Progress log

Branch `audit/fixes` (worktree `../elmahdi-fresh-audit`, based on `main`). The repository has **no `origin` remote**; the branch is local only. Use `tools/backup-source.sh` for an off-phone copy.

## Done
- Architecture map, coverage (`COVERAGE.md`), findings (`FINDINGS.md`), gap analysis, deploy notes, `docs/RECOVERY.md`.
- Coverage: every server file read in full; console, license-admin and Dart SDK libraries read in full this pass (long lines wrapped, not cut); framework config verified identical to templates; styles, text, fixtures, harnesses skimmed.
- Fixes, each its own commit with a test that fails without it: F-01 app lifecycle, F-02 event batches, F-07 push step-up, F-10 and F-12 sign-in throttling (soft shared cap, no refusal by crowding), F-11 backup download, F-13 lifecycle rows on permanent delete, F-15 password out of the idempotency hash plus purge, F-18 build guard keeping `owner.php` and `.env` out of zips; migration file; client diagnostic; `tools/backup-source.sh`; `tools/recover-owner.php`.
- Scans: `composer audit` and `npm audit` clean; git history (249 commits, all branches) has no secret value.

## Test results (final run of this session)
- `php test/*.php`: all 27 pass (analytics, app-backup, app-lifecycle, audit, backup-download, budget, client-info, crashes, database, disk, environments, feedback, flags, idempotency, licenses-admin, meter, migrations, owner, passwords, providers, push, race, recover-owner, trash, trial; `licensing-fixture.php` is a fixture, not a test).
- `python3 test/zip-guard.py` and `sh test/backup-source.sh`: pass.
- Console: `vue-tsc --noEmit` clean; `node test/ui/run.mjs` 2914 checks, 0 failures (2185 hostile renders).
- license-admin: 42 tests pass; syntax check 24 files, 0 failed.
- Dart SDK: see the final report for the per-file result (config, auth, feedback, backup, push, licenses, app, storage).
- `php -l` on every tracked API PHP file: no errors.
- Not run: `test/*.py`, `test/*.mjs` browser or live-server scripts (need a browser or a provisioned server).

## Still open (see FINDINGS.md)
F-03 (runtime check on the real host), F-04 per-app FCM credentials, F-05, F-06, F-08, F-09, F-14, F-16, F-17.
