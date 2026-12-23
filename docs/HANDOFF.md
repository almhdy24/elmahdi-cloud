# Handoff

Flow: **Codex implements** (this document, `UI-REDESIGN.md`, `DISK-USAGE.md`) then **Claude Code verifies** (`REVIEW-CHECKLIST.md`). One owner, personal use. Production is live (Waraqatak 1.6.2 uses the API): API changes must be additive, see `AGENTS.md` rule 1.

## State before this task (Codex's last report, 19 Dec 2026)

- All 16 console sections migrated to Vue 3 + TypeScript + Vite. Legacy settings and unregistered routes removed.
- Per-app storage selection, quotas and SDK support. Central email service (Resend and SMTP adapters). Database isolation, schema validation, indexes, revision protection. Analytics dashboard with date filters, event details and AI cost estimates.
- Passed: desktop and mobile browser tests, database concurrency tests, API integration tests, Dart analysis, release package verification.
- Release files in `release/`: `api.almhdy24.com.zip`, `panel.almhdy24.com.zip`, `elmahdi-cloud-dart.zip`.
- **Still unverified**: live provider integrations, and production hosting compatibility. Crash Reporting is deferred.

New facts since then: the production PHP settings (see `AGENTS.md`): PHP 8.5.13 FastCGI, `open_basedir`, a long `disable_functions` list, and **`display_errors` on**.

## Task for Codex

1. Create branch `ui-redesign` from the current main.
2. Implement the phases of `docs/UI-REDESIGN.md` in order. Phase 6.8 and `docs/DISK-USAGE.md` include the new Usage page and the `owner/disk` and `owner/disk-settings` actions.
3. After each phase: `npm run check && npm run build` (panel), `php -l` on touched PHP and the targeted tests for it, then commit and update the table below.
4. Do not run browsers or Playwright. Put anything that needs one in "Manual checks for the owner".
5. Do not deploy, do not touch production, do not commit secrets or SQLite files.
6. At the end, rebuild the release zips, write the summary section below, and stop. Do not review your own work beyond the checks above; Claude Code does that.

### Phase status (Codex updates this)

| Phase | Scope | Status | Commit | Notes |
|---|---|---|---|---|
| Cleanup 1 | align Analytics comparisons and keep Current together | local checks passed | this commit | Browser review pending. |
| Cleanup 2 | stack Analytics funnel selectors on narrow phones | local checks passed | this commit | Browser review pending. |
| Cleanup 3 | keep Remote Config publish feedback with the revision | local checks passed | this commit | Browser review pending. |
| Cleanup 4 | align Settings sections and disable unchanged saves | local checks passed | this commit | Browser review pending. |
| Cleanup 5 | show the active navigation group and reveal sidebar links | local checks passed | this commit | Browser review pending. |
| Cleanup 6 | clarify Overview store scope and group counts | local checks passed | this commit | Browser review pending. |
| Cleanup 7 | compact mobile key and provider rows | local checks passed | this commit | Browser review pending. |
| Redesign 7 | use blue identity and reserve amber for production and warnings | local checks passed | this commit | Types, UI suite and build passed. Browser review pending. |
| Redesign 6 | focus Overview on service state and urgent issues | local checks passed | this commit | Types, UI suite and build passed. Browser review pending. |
| Redesign 5 | group services by workflow and localize app scope | local checks passed | this commit | Types, UI suite and build passed. Browser review pending. |
| Redesign 4 | add typed grid columns and compact resource rows | local checks passed | this commit | Types, UI suite and build passed. Browser review pending. |
| Redesign 3 | standardize form fields and action hierarchy | local checks passed | this commit | Types, UI suite and build passed. Browser review pending. |
| Redesign 2 | place page actions beside titles and unify local tabs | local checks passed | this commit | Types, UI suite and build passed. Browser review pending. |
| Redesign 1 | consolidate console styles and design tokens | local checks passed | this commit | Types, UI suite and build passed. Browser review pending. |
| UI critical | Context changes, registration, sync defaults, push preview, Trash, app deletion, refresh errors and JSON validation | local checks passed | fix/ui-critical | vue-tsc and 3,156 SSR checks passed. Browser and phone verification pending. |
| Docs | correct the SDK path and panel map and record verification gaps | local checks passed | this commit | Check all 19 pages, English errors and API telemetry fields against the guide. Passed repository-docs and reran SQLite scale-limits, meter-concurrency and quota-isolation. |
| R2 | verify encrypted offsite downloads in a disposable restore drill | local checks passed | 77b94bc | Require an exact manifest, owner and console. Check sizes, hashes and SQLite integrity without importing MySQL. Local offsite and offsite-script passed with wrong key, missing file, substitution and corruption cases. |
| R6 | persist targeted config with optional stale fallback in 2.5.0 | local checks passed | a9dd086 | Revalidate cached ETags and allow transport or 5xx fallback only within the chosen age. Defaults to zero. Offline dart analyze, app.dart and config_cache.dart passed. |
| R5 | report request counts and scheduled maintenance health | local checks passed | b0bb2fd | Add best-effort telemetry, 26-hour job freshness and paged purge with integrity failure exits. SQLite operations, quota-isolation, offsite-script, sync-relay, sync-gateway, env-backup and health-ready passed. MySQL waits pending. |
| R4 | skip storage work for console-only reads | local checks passed | 97eac45 | Only config, flags and tokenless license checks bypass storage budgeting. SQLite quota-isolation with missing app store, flags, trial and licenses-admin passed. |
| R3 | protect core minute allowances before daily reservations | local checks passed | d495899 | Separate caller and app buckets for reads. Keep mutations on ordinary minute limits and preserve daily accounting. SQLite quota-isolation, shared-address and budget passed. |
| R8 | stage environment snapshots before console transactions | local checks passed | 0383a50 | Recheck identity and version before rotation or restore and audit. Staging needs room for all copies. SQLite env-backup and change-feed passed including a stale publication race. |
| R1 | scope metering locks to each project and app | local checks passed | 54a3f7d | One lock covers coupled counters and analytics. SQLite only. Passed meter-concurrency, meter, quota-isolation and event-insights. MariaDB concurrency pending. |
| UX | Panel mobile polish | local checks passed | 0c97371 | 2,914 UI checks, type check, one production build and extracted ZIP review. Merged to main. Refreshed the panel ZIP and SHA256SUMS in release/plesk/. See PANEL_UX_CHECKLIST.md and dist-zip/DEPLOY.md. |
| 1 | Dialog tone/typed/labels, SecretDialog, Settings danger zone, env identity | passed | 7380031 | Panel check and build, PHP lint and database recovery fixture passed. |
| 2 | Route-scoped context, stale-while-revalidate, session-expiry dialog | passed | 90ab916 | Panel check and build passed. Route and session behavior awaits manual checks. |
| 3 | Tokens, shell, scope bar, accessibility | passed | bfa9bdc | Check and build passed. Visual and keyboard checks remain manual. |
| 4 | Overview status page + attention rules | passed | 4d8ebb5 | Check, build, PHP lint and overview metadata fixture passed. |
| 5 | Phone shell: bottom tabs, scope sheet, bottom-sheet dialogs | passed | 856e7b0 | Check and build passed. Device checks remain manual. |
| 6 | Page polish, Activity page, formatting helpers, Usage page, `owner/disk` API | passed | bf6276b | Check, build, PHP lint, disk and database fixtures passed. Live modules responded on loopback. Browser checks pending. |
| 8 | Free trial, license admin API (`licenses.manage`), console Free trials and Admin API card, Dart `startTrial` and `CloudLicenseAdmin` | passed | see `git log` (`api: server-enforced free trial`) | SQLite and MariaDB suites pass; `test/trial.php`, `test/licenses-admin.php`, `sdk/dart/test/licenses.dart`. HTTP gateway wiring not exercised end to end (no server was running). Re-import `control-mysql.sql` on MySQL. See `docs/LICENSING.md`. |
| 9 | Push notifications (FCM): `fcm` connector, `push.register` scope and app routes, owner `push-send/list/devices/purge/test`, chunked sends with a cursor, console Push tab and Firebase provider, Dart `CloudPush` | passed | see `git log` (`api: FCM push notifications`) | SQLite and MariaDB suites pass (`test/push.php`, plus every existing suite); gateway smoke drives the real routes with a fake provider that only exists under `php -S`; panel `vue-tsc` and `test/ui/run.mjs`; `sdk/dart/test/push.dart`. No real FCM round trip. Re-import `control-mysql.sql` on MySQL (additive). See `docs/PUSH.md`. |
| 10 | Trash: soft delete and permanent purge of environments and projects (`trash`, `trash-list`, `trash-restore`, `trash-purge`, auto purge), console Trash tab and danger zone | passed | see `git log` (`api: environment Trash`) | SQLite and MariaDB: `test/trash.php` plus every existing suite; gateway smoke drives all app routes to `410 project_trashed`, restore, purge, reuse (both drivers). MySQL needs the ALTER in `docs/DEPLOY-PLESK.md` (step 2b.3b) for existing databases; checked on a legacy-schema MariaDB (`schema_outdated` before, works after). No real R2. See `docs/TRASH.md`. |
| 11 | App config files, Add-app wizard, Dart `CloudConfig` | passed | see `git log` (`panel: Add-app wizard and config file download`) | Browser-built file (`src/cloudConfig.ts`), unit-tested in `test/ui/run.mjs`; `sdk/dart/test/config.dart` reads files written by the TS builder. Download and Copy buttons and the wizard clicks are untested in a browser. See `docs/CLOUD-CONFIG.md`. |
| 12 | Feedback inbox: `feedback.write` scope, app routes `feedback/{send,attach,mine}` (multipart attachments, duplicate detection, limits), owner `feedback-list/get/update/reply/delete/export`, signed attachment links, optional reply email, console Feedback page, Dart `CloudFeedback` | passed | see `git log` (`api: Feedback inbox and per-user App data backup`, `panel: Feedback inbox and App data backups pages`, `sdk: CloudFeedback and CloudBackup`) | `test/feedback.php` on SQLite and MariaDB, `tools/gateway-smoke`, `test/ui/run.mjs`, `sdk/dart/test/feedback.dart`. Needs `control-mysql.sql` imported again on MySQL (additive). Docs: `docs/FEEDBACK.md`. |
| 13 | App data backups: `backup.use` scope, app routes `backup/{put,list,get,delete}` (versions, `expected_version`, checksum, quotas), owner `backup-settings/stats/purge-user`, restore and account-deletion cleanup, console App data backups page, Dart `CloudBackup` | passed | same commits as 12 | `test/app-backup.php` on SQLite and MariaDB, gateway smoke, UI harness, `sdk/dart/test/backup.dart`. Docs: `docs/APP-BACKUP.md`. |
| 7 | Prettier formatting commit (optional) | skipped | | Optional formatter would add a dependency and a repo-wide diff. |

If the budget runs out, mark the remaining rows `not started` and list what is left. A smaller finished set beats a larger half-done one.

### Decisions log (Codex appends one line per non-obvious decision)

- Phase 1. Imported the handoff archive and initialized main locally because this workspace had no Git repository. Recovery computes the current digest on demand only.

- Phase 2. Use named scoped links throughout. Keep data mounted for same-scope refresh only. Block navigation until a one-time value has been acknowledged.

- Phase 3. Kept the Security and Recovery links until Activity replaces them. Use the existing Environment list instead of creating missing environments.

- Phase 4. Added the missing summary fields to the owner view. The error meter uses AI and mail failures only. Budget warnings follow in phase 6.

- Phase 5. Activity tab points to Recovery until phase 6 merges the routes. Kept the existing responsive table rules.

- Phase 6. Change the workspace after confirmed navigation so cancelled lazy routes keep the current page. Keep navigation mounted between sections. Usage measures managed directories only, caches results, and records complete UTC days on demand. The owner enters external usage and budget in MiB.

### Deviations from the spec (Codex appends; say why)

- Phase 1. Registration can precede verification, so the warning states who can register without promising verification.

- Phase 4. The original View did not include backup, published config, storage usage or collection count on Overview.

- Phase 6. No safe provider probe or user/file search API exists. Search is labelled as local to the current page (100 users or 50 files). R2 totals come from tracked metadata. No external provider calls or live host tests.

### Manual checks for the owner (browser or real host needed)

- [ ] Run [the phone review](PANEL_UX_CHECKLIST.md) with the system keyboard, gesture navigation and safe areas. Fixture screenshots cover Chromium only.

- License admin on a local phone browser at 400px in light and dark mode — check long labels, feature chips, IDs, forms and result pages for horizontal scrolling. Try copy actions, preview updates and Issue another with test data.

- [ ] Reload on `#/p/<project>/prod/config` keeps project and environment.
- [ ] Prod band visible; test environment has no band; switching test/prod keeps the section.
- [ ] Delete-file, revoke-license, restore and log-out-everywhere dialogs show red confirm with a specific verb.
- [ ] Creating a key: Esc and backdrop do not close the dialog until "نسخت المفتاح" is ticked; copy works; closing clears it.
- [ ] After disabling a user, the search text and scroll position remain.
- [ ] Let the session expire with a form open: re-login dialog appears and the form content stays.
- [ ] Phone (360px): bottom tabs, scope sheet, dialogs as bottom sheets with the keyboard open, no horizontal scroll.
- [ ] Usage page numbers roughly match Plesk's disk usage; budget edit works; warning rows appear at the thresholds.

- [ ] On the local phone at http://127.0.0.1:8787/ reload once. Confirm the icon tabs, compact headings and labelled mobile rows. Check rapid switching, back/forward, slow responses, and the Activity tabs. Note the route and action if the screen goes blank or shows an old layout.
- [ ] Try a stale project link and open the default project. Confirm a failed section import offers a reload. Check long Arabic labels and LTR values on small screens.
- [ ] With disposable local data, check Usage cache age, budget conflicts, app attribution, R2 separation and narrow layouts. Any Plesk comparison is a future owner check only.

### Summary

- Completed phases 1–6 on `ui-redesign` from the local baseline. Added scoped navigation and re-login, safer confirmations and secret handling, an actionable Overview, responsive navigation and workspaces, Activity, and Usage. Existing Security and Recovery URLs redirect to the corresponding Activity tabs. Skipped optional phase 7 to keep the diff focused.
- Panel type checking and production build passed for each required phase. PHP lint and targeted local database and disk tests passed. Disk fixtures exercise accounting, privacy, timeout, budget validation and stale versions, owner authentication, refresh locks, cache and history.
- Replaced the old local static preview with Vite at http://127.0.0.1:8787/ and left the local API at port 8788. HTTP checks found the new router, CSS and components. The owner reported old styling and intermittent breakage during editing. A transient missing module during hot updates and premature scope changes were addressed. The exact device symptom still needs a browser check.
- Rebuilt `release/api.almhdy24.com.zip`, `release/panel.almhdy24.com.zip` and `release/elmahdi-cloud-dart.zip`. Verified SHA256SUMS, archive integrity, panel output and selected API and SDK files against local sources. No production fixtures, live credentials, browser runs, deployment or host changes in these phases. The independent review is outstanding.

## Task for Claude Code

Follow `docs/REVIEW-CHECKLIST.md`. Write `docs/REVIEW-REPORT.md`, fix P0 and P1 in small commits, re-verify each.

## Prompts to paste

**Codex** (from the repo root):

```
Read AGENTS.md, docs/HANDOFF.md, docs/UI-REDESIGN.md and docs/DISK-USAGE.md completely, then implement the phases in order on a new branch named ui-redesign. Start with phases 1 and 2. After each phase run only: npm run check and npm run build inside panel.almhdy24.com, php -l on touched PHP files, and the targeted tests for the area you changed. Commit per phase and update the phase table in docs/HANDOFF.md. Do not run browsers, Playwright or any heavy tool. Do not deploy and do not touch production. Keep Dialog, Grid, Scopes and api.ts changes backward compatible. Be economical: do not re-read unchanged files and do not print large outputs. Do not ask for approval on minor things; decide, proceed, log the decision in docs/HANDOFF.md. When done, rebuild the release zips and fill the Summary section. Double check the Double check: before reporting any step as verified, re-verify it by a second method.
```

**Claude Code** (after Codex finishes):

```
You are the verifier. Read CLAUDE.md, AGENTS.md, docs/HANDOFF.md and docs/REVIEW-CHECKLIST.md completely. Review the ui-redesign branch against main in this order: security, logic, structure and ordering, personal-use fit, hosting compatibility. Static review first (git diff, grep, php -l, npm run check, npm run build, targeted PHPUnit). Do not run Playwright, browsers, emulators or any heavy tool; put browser-only checks in the report as owner manual checks. Write docs/REVIEW-REPORT.md in the format from the checklist. Then fix P0 and P1 findings in separate small commits, each re-verified, without refactoring beyond the findings. Do not deploy. Do not ask for approval on minor things; decide, proceed and report. Double check the Double check: re-verify every claim you mark as verified with a second independent method before reporting done.
```


## API hardening branch (`api-hardening`), status

Spec: `docs/API-HARDENING.md`. Gap table: `docs/GAP-ANALYSIS.md`. Reference: `docs/API.md`. Decisions: no `npm ci` (the owner's Vite dev server runs on 8787); `vue-tsc` and `vite` are called through `node`. Refresh reuse has a 30 s grace so a lost reply can be retried by signing in. Backups keep three, the oldest drops on a fourth and the reply says so. Health is a plain owner action `health`, not a separate route.

| Step | Status |
|---|---|
| Console P2s (messages, noindex, robots, `.user.ini`, HSTS) | done |
| Restore safety copy; last 3 backups; restore by any kept digest | done |
| Argon2id/bcrypt-12, rehash on login (users and owner), decoy check | done |
| Owner audit events (login, failed login, logout) in Activity | done |
| Password required to delete files (console sends it) | done |
| Refresh reuse detection, account deletion, reset/verify tests | done |
| Error envelope `message_key` and `details`; stale edits return the stored revision | done |
| Dart SDK accounts and documents clients | done |
| Owner `health` action feeding Overview attention | done |
| Gap analysis and API.md | done |
| R2 objects removed with account deletion, failures queued (`remote_cleanup`) and retried | done |
| Persistent rate limits (IP, person, app), real `Retry-After`; `test/budget.php` | done |
| Idempotency keys (documents, local files, license redeem), SDK key per mutation and retries | done |
| Per-service body limits and upload cap; owner action table; TS types vs live responses | done |
| User search over all accounts; forced update and maintenance status; change feed; crash reports | done |
| SDK 2.2.0: `CloudApp` (config, notices, events, crash), `changes()`, retries; every `lib/*.dart` is zipped | done |
| Python tests and `race.php` run against a temporary `php -S` on 8789 (stopped by pid) | all pass |
| Release zips rebuilt, SHA256 OK, panel zip equals `dist/`, API zip clean | done |

Tests passing: all of `test/*.php` (database, disk, passwords, owner, analytics, providers, idempotency, budget, flags, crashes), `test/api.py`, `platform.py`, `storage.py`, `licenses.py`, `race.php`, `sdk/dart/test/auth.dart` and `app.dart`; `vue-tsc` and `vite build` pass. Each new test was checked to fail with its change reverted.

Decisions logged: `register` is not idempotency-keyed (unique email; a stored reply would hold tokens); owner actions are protected by the project `version`; the temporary test environment had old `test-*` projects removed from `private/test/cloud/control.sqlite` to get under the 12 project cap (fixture only; a copy was kept in the session scratchpad); push was skipped (a sender needs a Firebase service account and OAuth signing that cannot be tested offline).

Remaining, in priority order (all in `docs/GAP-ANALYSIS.md`):
1. FCM push: token registry plus sender behind the provider abstraction.
2. Per-account login throttling (needs an HTTP test that does not collide with the per-IP limit); per-user AI caps.
3. Export of a user's data; raise or chunk the 1 MiB file limit; payments hook (issue a license for an order id, idempotent).
4. Web SDK and quickstart snippets in the Keys page; deep read of `TransactionalMail`.
5. Request log with request id; lazy maintenance; backup encryption; provider health.
6. Owner password re-entry for `backup` is not required (low risk, noted).

### Manual checks for the owner (added)

- [ ] Delete a test account that has R2 objects; confirm the objects disappear, or that `remote_cleanup` keeps them until R2 works again.
- [ ] In an app, send the same create twice with one `Idempotency-Key`: one document, second reply has `Idempotent-Replay: true`.
- [ ] Analytics shows crashes sent with `crash.write`; Accounts search finds an old user beyond the newest 100.
- [ ] Config values `min_version` and `maintenance` give the expected `status` in the app.

- [ ] On the host: `curl -I https://api.almhdy24.com/.user.ini` gives 403; headers show `X-Robots-Tag` and `Strict-Transport-Security`; `php -r 'var_dump(defined("PASSWORD_ARGON2ID"));'`.
- [ ] Overview shows the health row only when something is wrong (for example display_errors on).
- [ ] Create a backup four times: Activity lists three; restore an older one; confirm `<id>.prerestore.backup` appears on disk.
- [ ] Deleting a file asks for the owner password.
- [ ] After a failed owner login, Activity shows the failed attempt.

### Manual checks for the owner: push notifications

- [ ] Providers, Firebase Cloud Messaging: upload the service-account JSON, press Test (expects "Firebase accepted the service account"). Nothing here was run against Google.
- [ ] Apps: turn on `push.register`, issue a new public key, register a real phone with `CloudPush.register`, and see it in Notifications, Push, Devices.
- [ ] Send one message to "One installation" (use Send to this on the device row) and check it arrives, including an Arabic title.
- [ ] Uninstall the app, send to All devices: the dead token must show under Removed and disappear from Devices.
- [ ] Opt out with `setEnabled(false)`: the device must stop being counted in the audience.
- [ ] A send of more than 200 devices: after the first step the Continue button appears and finishes the rest.
- [ ] On the host: `display_errors` is off for the API (see `docs/DEPLOY-PLESK.md`), and the Plesk PHP curl can reach `oauth2.googleapis.com` and `fcm.googleapis.com` (outbound HTTPS is not blocked).
- [ ] MySQL only: re-import `control-mysql.sql` once (additive) before the first push call.

## Release branch `release/plesk` (from `english-ltr`)

Branch checked: `english-ltr` contains `ui-polish` and `api-hardening` (`git merge-base --is-ancestor` for both). Nothing merged into `main`.

| Item | State |
|---|---|
| `tools/make-plesk-release` | Done. One PHP script: builds the panel from clean (`vue-tsc`, `vite build`), stages the API (app, `system/`, runtime vendor only, public, writable skeleton, fresh `.env`, fresh `owner.php`, empty `control.sqlite`), sets modes, `php -l` on every file, zips with modes stored, writes `SHA256SUMS` and `PRIVATE-credentials.txt` (600), then runs the verifier. Fails on any problem. Refuses to build with uncommitted changes in shipped sources. |
| `tools/verify-plesk-release` | Done. 122 checks: integrity, allow-list, modes by two methods, secrets scan, panel equals `dist/`, and a real smoke test (login with a generated TOTP code, owner actions, CORS, leak checks) on a temporary `php -S`, then a second pass with another HTTP client. |
| Panel static files | `static/.htaccess` (CSP without `unsafe-inline`, HSTS, cache rules, compression, MIME), `404.html` and `404.css` (CSS is a file because the CSP forbids inline styles), `robots.txt`. `tools/package.py` allow-list extended for the two new files. |
| `docs/DEPLOY-PLESK.md` | Done: ordered Plesk checklist, permissions click path and Scheduled Task one-liner, nginx and Apache snippets (nginx tested), post-deploy curl checks, upgrade and rollback, do-not list, verification record. |
| Not verified | Apache `.htaccess` behaviour, Plesk nginx/Apache interplay and `mod_remoteip` (no Apache on the phone); CSP in a real browser; HTTPS-only cookie behaviour. See the doc. |
| `license-admin/` | Filtered CSV, copy actions, issue defaults and preview, daily timeline, expiry and recent issue lists, and phone layout complete. Trials removed. All 42 tests passed locally. Browser checks pending. |

Owner manual checks: after deploying, run the curl block in step 8 of the guide, open the panel with DevTools and confirm no CSP violation, log in, create `my-app` with a `prod` environment, create a backup and one key.

### Manual checks for the owner: Trash and config files

1. Production MySQL: run the `ALTER TABLE projects ...` from `docs/DEPLOY-PLESK.md` (2b.3b). Then Project settings > Trash must stop showing the "needs one change" notice.
2. Create a throwaway environment (`scratch/test`), add an app, then Move to Trash: the app must get `410 project_trashed` at once, and the environment must vanish from the picker. Restore it, then trash it again and Delete permanently (after one minute): confirm the name can be created again.
3. With a real R2 bucket and one uploaded file in a throwaway environment, Delete permanently and confirm the object is gone from the bucket.
4. Add app (wizard): download the file in a real browser on the phone and open it; check Copy on a phone browser; check the web snippet on a test page served from the registered origin.
5. Trash an environment on Plesk and confirm the automatic purge only happens after 30 days (or temporarily set `purge_after` in phpMyAdmin to a past time and open any console page).

### Manual checks for the owner: Feedback and App data backups

1. Console, Apps: turn on `feedback.write` (and `backup.use`) for an app, issue a new public key. Feedback and App data backups then show their empty states with the SDK snippet.
2. Send a report from a test build with a PNG attached. In Feedback open it: the image preview must load (needs the CSP `img-src` entry for `https://api.almhdy24.com` in the deployed `.htaccess`) and the link must stop working after 5 minutes.
3. Reply with and without a contact address; with the Email provider off no mail must go out. Check the sender sees the reply with `CloudFeedback.mine()`.
4. Re-import `control-mysql.sql` on the production database before first use (adds five tables, changes nothing else).
5. In a test build encrypt a blob, `put` it from two devices with `expectedVersion` and confirm the second gets a conflict; delete the account and confirm the backups are gone (App data backups, Largest users).

## Sync relay (branch `feat/sync-relay`, Claude Code, 22 Dec 2026)

| Item | State |
|---|---|
| Relay, contract `waraqatak-sync` **v1.0.0-rc.2** (tag at `470f0ca`) | done; `docs/SYNC_RELAY.md`; the 22 rc.1 readings resolved in `docs/SYNC_RELAY_NOTES.md` |
| Sync link (`waraqatak-windows` joins `waraqatak`), origin app per device, host switches | done; owner action `sync-link`, console Sync link card |
| Licence freshness (`hello_required`), key delivery, rotation on unlink, multi-part snapshots, 5-minute slots | done; migration 2 of `sync.sqlite` |
| Tests | `test/sync-relay.php` (vectors incl. `snapshot_parts.json`, mutation-checked), `test/sync-gateway.php`, panel SSR, `test/interop/` (real package vs real relay, sodium and GMP) |
| Tools | `tools/live-diff` (live baseline), `tools/make-patch-zips`, `tools/gateway-smoke` fixed (ALL OK) |
| Zips | `dist-zip/api-sync-rc2-patch-20261222-0909.zip`, `dist-zip/panel-sync-rc2-20261222-0909.zip` (guard OK, reproducible) |
| Deployed | no. Production already serves Waraqatak 1.6.2: run `tools/live-diff` first |

### Manual checks for the owner: sync relay

1. Download the live API folder and run `tools/live-diff <folder> --all-baselines`; act on "LOSES SERVER EDIT" and the MySQL steps.
2. Preflight through a Plesk Scheduled Task ("Preflight without SSH" in `docs/SYNC_RELAY.md`): Ed25519 AVAILABLE; delete the task.
3. The body-size check in `docs/SYNC_RELAY.md` ("Hosting settings") answers JSON `denied` 403, not an HTML error.
4. Console, Sync on a phone browser at 400 px: switches, Sync link card and its two dialogs (password), groups table.
5. Two real devices (Windows PC on `waraqatak-windows`, phone on `waraqatak`) after the link: pair, sync both ways, unlink; then "Turn sync off now" stops both.

## Review fixes (branch `fix/review-2026-12-23`, Claude Code, 23 Dec 2026)

Plan and per-item status: `docs/AUDIT/REVIEW-2026-12-23.md`. Phases A, B and C done; phase D (owner's requests: scale to about
20,000 users, events, API key labels) done except D3/D4 (decided: no code, see the plan) and part of D9. Every fix has a test that
failed on the old code. Final run: 46 of 46 PHP suites (PHP 8.5.12, SQLite), panel type check and build, UI harness 3,117 of
3,117, license-admin 42 of 42, `dart analyze` clean with the SDK tests passing. Nothing pushed, merged or deployed.

Deploy notes (owner): MySQL needs `migrations/2026-12-23-key-meta.mysql.sql`, `migrations/2026-12-23-event-insights.mysql.sql` and `migrations/2026-12-23-owner-alerts.mysql.sql`
(both additive; `preflight.php` now lists anything missing). SDK 2.4.1 is drop-in; events **with properties** need this server.

### Manual checks for the owner: review fixes

- [ ] Run `preflight.php` once on production (HelioHost, Plesk Scheduled Task): every line PASS with the MySQL console database (A6).
- [ ] Console, Activity, Backups: Create backup lists the shared store and every app with private data, with counts; download one app's backup (A1).
- [ ] Overview at an app's 80 % and 100 % of its daily limit shows the warning with the reset time in Khartoum time (A3).
- [ ] Sync page on a phone (360 px): the sticky buttons sit above the navigation bar (C7). Keys and Licenses are shorter (C8).
- [ ] Shared carrier addresses (B6): watch `refused.too_many` in Analytics for the first days after deploy.
- [ ] Point an uptime monitor at `GET /api/v1/health/ready` (B5).
- [ ] Off-host backups: follow docs/OFFSITE-BACKUP.md (key offline, R2 bucket and token, .env, daily Scheduled Task), then Run Now and decrypt one file with tools/offsite-decrypt.php.
- [ ] Settings, Alerts: enter your email; with a Resend provider (or SMTP in .env) you get one email when an app hits its daily limit.
- [x] GitHub: branch pushed; `ci.yml` green on run 51431769543 (SQLite and MariaDB 10.11 suites, console, license-admin, SDK). The repository was made public on 23 Dec 2026 (owner's decision) so Actions could run.
- [ ] Waraqatak: re-vendor SDK 2.4.1 (commit 58d8081); ship events with properties only after this server is deployed.

### Manual checks for the owner and verifier (2026-12-24 review)

- On disposable MariaDB, race final reservations, AI adjustments, core and ordinary requests and independent apps. Confirm named lock waits and timeout counts and check that unrelated metering progresses during a large backup.
- On a real phone with a private config storage adapter, restart offline inside and beyond the stale window. Check maintenance and update behavior, then reconnect and revalidate.
- In a disposable environment, inspect the two scheduled job receipts, elapsed purge time, staging disk headroom and recovery of a representative MySQL JSONL export. The offline file drill checks digests and SQLite integrity only.

### Manual checks for the owner: UI fixes (fix/ui-critical, Codex, verified by Claude)

- [ ] Switch app, environment and project quickly on a slow network: Sync, App backups, Feedback and Push never show the previous scope's data.
- [ ] Register an app with server-only scopes: the wizard finishes without a public key.
- [ ] Sync: edit the environment defaults with a targeting rule present; "Turn sync off now" says what it changes.
- [ ] Push: change the audience during the preview; Send stays blocked until a fresh preview matches.
- [ ] Trash the last environment, reload: Welcome offers Trash, and restoring works.
- [ ] Apps: Delete app on an active app (typed name on production); if the second step fails, the app stays archived with a clear message.
- [ ] Break the network after a save: the page says it saved but could not refresh, and Retry works.
- [ ] Config and Database: invalid JSON names the field and keeps your input.

### Manual checks for the owner (ui/redesign, 24 Dec 2026)

- [ ] Check long key labels, Copy, Details and menus on phones. Compare configured and unconfigured providers and desktop columns.
- [ ] Switch stores on Overview and compare local usage, collection counts and grouped environment totals.
- [ ] Open Keys and Storage objects with More closed. Directly load Analytics and resize to check the active sidebar link.
- [ ] Check Settings widths, row separators and stacked phone actions. Edit and discard to check Save.
- [ ] Check Publish and the revision summary before and after a draft edit.
- [ ] Check all funnel prompts at 360px and the date filters in two columns.
- [ ] Compare environments with and without activity. Check Current on one line, aligned numbers and zero budgets.

Use disposable local data at 360px and 1366px. Repeat in light and dark, with both densities. Test a long Arabic name next to an LTR ID. Use a local environment named prod to inspect the warning. Cancel confirmations.

| Page | Phone | Desktop |
|---|---|---|
| Sign in | Keyboard leaves Sign in reachable | Blue EC mark, focus order and error contrast |
| Shell | Project and environment fit alongside search. Open More and the owner menu. | Check six sidebar groups, selected destination, search and theme changes. |
| Overview | Critical issues first, setup collapses and service rows wrap | Compare scope changes, limits, service states and UTC totals with source pages |
| Apps | Open Add app, verify wizard and row Details | Check header action, identity, row menu and density |
| API keys | Filter, expand scopes and copy an ID | Check disabled actions, statuses and empty filter result |
| Remote Config | Search and open Add value with keyboard up | Check Publish placement and disabled state on unchanged draft |
| Authentication | Switch shared and private users | Check search and verification states |
| Licenses | Swipe tabs and expand device details | Check Issue license, trials and Admin API selection |
| Database | Select an app and open Add document | Check revision copy and editor sizing |
| Storage | Switch Local and R2, check long filenames | Confirm Storage stays selected and scope applies to Local |
| Sync | Scroll quota form and check sticky actions | Compare environment defaults and app overrides |
| App data backups | Check long IDs and removal confirmation | Check user sizes and quota alignment |
| Notifications | Switch In-app and Push and check preview | Verify Publish message only appears on the relevant tab |
| Email | Check sender fields and delivery rows | Check limits and delivery status |
| Feedback | Open a ticket, type a reply and return | Check filters and inbox/detail layout |
| Providers | Open a setup dialog and cancel | Check provider names, status and focus return |
| AI Gateway | Open Add route and inspect model fields | Check token, cost and error columns |
| Analytics | Check filters, chart labels and table overflow | Compare numeric alignment in both densities |
| Activity | Swipe through log, sessions, backups and Diagnostics | Check backup action, server checks and links to services |
| Environment settings | Open Owner alerts and Trash, check save clearance | Review service changes and confirmation hierarchy |
| Hosting and disk | Check category legend, quota controls and history | Compare bar segments with legend and confirm warning contrast |
