# Progress log

Branch `audit/fixes` (worktree `../elmahdi-fresh-audit`, based on `main`). The repository has **no `origin` remote**; the branch is local only. Use `tools/backup-source.sh` for an off-phone copy.

## Done
- Architecture map, coverage (`COVERAGE.md`), findings (`FINDINGS.md`), gap analysis, deploy notes.
- Every server file under `api.almhdy24.com/app/Cloud`, the gateway, non-template config and the public folder read in full; console core and license-admin read (long lines truncated, so partly marked partial); other console pages and the Dart SDK pattern-searched only.
- Fixes (each its own commit with a test): F-01 app lifecycle, F-02 event batches, F-07 push step-up, F-15 password out of the idempotency hash, F-11 backup download, F-13 lifecycle rows on permanent delete, ignore rules, migration file, client diagnostic (F-03 tooling), `tools/backup-source.sh`.
- Scans: `composer audit` and `npm audit` clean; git history (249 commits, all branches) has no secret value.

## Still open (see FINDINGS.md)
F-03 (runtime check), F-04 per-app FCM credentials, F-12 login lockout by flooding, F-18 owner.php handling (process), F-05, F-06, F-08, F-09, F-10, F-14, F-16, F-17.

## Not covered
Console pages other than the core, Dart SDK beyond a pattern search, test suites (run, not read), CSS and fixtures.
