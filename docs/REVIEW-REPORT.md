# Review report
Commit reviewed: 39c6d48   Date: 2026-12-19   Reviewer: Claude Code

Baseline note: `ui-redesign` and `main` point at the same commit, so `main...HEAD` is empty. The diff was taken against `b15bfba` (the local baseline commit, 7 commits before HEAD).

## Summary
- Verdict: no P0 and no P1 found in the reviewed areas. Nothing was fixed, so no fix commits were made.
- Counts: P0 0, P1 0, P2 5.
- Biggest risk: the review was a targeted static pass, not exhaustive (see "Not reviewed / limits"). The largest unproven area is real-host behaviour (display_errors, headers, flock, mail), which only the owner can check.
- The Vite dev server on 127.0.0.1:8787 was left running and still answered 200 after the build.

## Findings
| ID | Sev | Area | Where | What is wrong | Evidence | Fix | Status |
|----|-----|------|-------|---------------|----------|-----|--------|
| R1 | P2 | Messages | `panel/src/messages.ts` | Console-relevant codes have no Arabic text: `not_found`, `project_limit`, `backup_failed`, `restore_failed`, `checksum_mismatch`, `backup_exists`, `unknown_action`. The user sees the generic "تعذر تنفيذ الطلب" plus the raw code. | Python regex diff of PHP codes against `messages.ts`/`api.ts` keys; `api.ts:74-75` shows the fallback. | Add the Arabic strings. | fixed 8d444ab |
| R2 | P2 | Panel headers | `panel/static/.htaccess` | No `noindex` (no `X-Robots-Tag`, no robots.txt). The API `robots.txt` is `Disallow:` (allow all). | `.htaccess` read; `static/` has no robots.txt. | Add `X-Robots-Tag`, robots.txt. | fixed b18a926 (panel and API) |
| R3 | P2 | Hosting | repo | No `.user.ini` is shipped. The API forces `display_errors=0` only through `Config/Boot/production.php`, which loads when `CI_ENVIRONMENT` is unset or `production`. That default holds, but a host that sets `CI_ENVIRONMENT=development` would show traces. | `Boot.php:233-237` defaults to `production`; `production.php:15`. | Shipped `public/.user.ini` (display_errors=0, log_errors=1) denied by `.htaccess`; in-code forcing kept. | fixed b18a926; host check still needed |
| R4 | P2 | Usage UI | `Usage.vue` `trend` | With an empty history, `Math.min()` is `Infinity` and the sparkline points become `NaN`. Partial scans are never written to history, so a first scan that is always partial gives no history. | Code read (`Usage.vue:19-23`). | None needed: `Usage.vue:68` wraps the sparkline and `trend` in `v-if="history.length"`, so `trend` is not evaluated when empty. | withdrawn (false positive, found in pass 2) |
| R5 | P2 | Tooling | `panel/package.json` | In this Termux shell `npm run check` fails with `vue-tsc: not found` (exit 127) although `node_modules/.bin/vue-tsc` exists. Running the same tools through `node` works. | `npm run check` exit 127; `node node_modules/vue-tsc/bin/vue-tsc.js --noEmit` exit 0. | Environment quirk. Run through `node` here. | open |

## Verified OK (with two methods each)
| Claim | Method 1 | Method 2 |
|---|---|---|
| Panel type-checks | `node …/vue-tsc.js --noEmit`, exit 0 | `npm ls --omit=dev` plus a successful `vite build` (which runs after the same sources) |
| Panel builds | `vite build` exit 0, 27 files | Rebuilt `dist/` is byte-identical to `release/panel.almhdy24.com.zip` (SHA-256 per file, 27 against 27, no differences) |
| Runtime deps are only `vue` and `vue-router` | `npm ls --omit=dev` | `package.json` read |
| PHP lints clean | `php -l` on `DiskUsage`, `DiskMeasurement`, `Projects`, `Owner` | `php test/disk.php` and `php test/database.php` both ran and printed PASS lines |
| Disk and DB targeted tests pass | `php test/disk.php` ("…lock passed") | `php test/database.php` ("PASS …restore") |
| `owner/disk` and `owner/disk-settings` are owner-gated | `Gateway::owner` requires `X-Cloud-Console: 1`, then `Owner::handle` requires a live session for every non-login action before `Projects::handle` runs | `Projects::handle` is reached only through `$owner->handle(...) ?? $this->projects->handle(...)` (`Gateway.php:112`) |
| Disk response has no absolute paths | `DiskMeasurement::measure()` return fields read | `DiskUsage::present` adds only settings, totals, history |
| Disk measurement is bounded and not run on every view | 5 s budget in `available()` | Overview and Usage use `cached_only`/60 s cache; `view` never calls `DiskUsage` |
| No disabled PHP functions are called | `rg` for `exec(`, `shell_exec(`, etc. | The only hits are `PDO::exec` in `Store.php` |
| Panel has no `v-html`, `innerHTML` or `eval`; `localStorage` holds only `cloud.last` | `rg` over `src` | `api.ts:46,89` and `Shell.vue:33` are the only storage uses |
| One-time secret cannot be dismissed without acknowledgement | `SecretDialog.vue`: `@cancel.prevent="close"`; `close()` forgets only when `ack` is true; button `:disabled="!ack"` | `change()` sets the secret before `refresh()`, so a failed refresh cannot lose it |
| `Dialog` and `Scopes` changes are additive | `git diff` shows only new optional props; old props are kept | `vue-tsc` compiles all 15 pages |
| Key revoke needs no password, same as before | Server password list (`Owner.php:~71`) has no `revoke` | `Keys.vue` sets `:password="action!=='revoke'"`; the diff did not change this |
| Errors do not reach the client | `Gateway::run` catch maps non-`Fault` to `unavailable` 503 and logs only class, basename and line | `production.php` sets `display_errors=0`; `ENVIRONMENT` defaults to `production` |
| Release zips contain no secrets or tests | `unzip -l` grep for `.env`, `.sqlite`, `.map`, `node_modules`, `.git/`, `tests`, `.log`, `owner.php`, `.backup`, `private/`: no hits | `SHA256SUMS` check: all three OK |
| Nothing sensitive is tracked | `git ls-files` (excluding vendor) for `.log`, `.png`, `sqlite`, `.env`, `.zip`, `.user.ini`: none | `git status` clean; `dist/` and `release/` are gitignored |
| CORS and CSRF for owner actions | Preflight allows one origin with credentials, custom header `X-Cloud-Console` required, POST only (`Gateway.php:98-103`) | `Routes.php` `match(['post','options'])` only |
| Login requires password and a fresh TOTP step | `Owner::handle` login: password check, 6-digit OTP, `verifyKeyNewer`, then an atomic `step<?` update | Credential attempts are limited by `limit('credentials',10)` and persisted `Budget::check` |

## Owner manual checks (need a real browser or the real host)
- [ ] All items in `docs/HANDOFF.md` "Manual checks for the owner" (route reload, danger dialogs, session expiry, 360 px layout, Usage numbers).
- [ ] On the host: PHP 8.5.x FastCGI, extensions `sqlite3`, `fileinfo`, `bcmath`, `curl`, `mbstring`. Check with `php -m` or a Plesk PHP info page.
- [ ] `display_errors` is Off for the API domain (Plesk PHP Settings). Confirm the API does not set `CI_ENVIRONMENT=development`.
- [ ] `curl -I https://panel.almhdy24.com/` shows CSP, nosniff, Referrer-Policy and X-Frame-Options.
- [ ] `curl -I` on `/.env`, `/.user.ini`, any `.sqlite`, and `/writable/` returns 403 or 404 on both domains.
- [ ] `writable/cloud/` is outside the web root or denied, mode 0700, writable by the PHP user.
- [ ] Two simultaneous requests (for example two Usage refreshes) behave: one succeeds, the other gets `disk_busy`, and SQLite shows no lock errors.
- [ ] Send a test mail through Resend and through SMTP to an address you control.
- [ ] Usage page: enter your Plesk quota as the budget and compare the measured total.

## Not reviewed / limits
- No browser, Playwright or emulator was run, as required. All UI behaviour (layout, keyboard, session-expiry flow) is unverified.
- Not read in depth: Licensing, Data, Objects, Ai, Email, Connectors and Backup/Restore PHP, and the SDK. These were mostly unchanged since the baseline. The only changes to `Projects.php` were the overview, recovery-digest and disk dispatch.
- The error-code diff is regex-based: it contains noise such as `string` and `number`, and it may miss codes built dynamically. The first run of this comparison was invalid (both lists held `rg` help text), so it was redone in Python.
- API security headers, `.user.ini`, the TS-versus-PHP type comparison and the password-gate table were not completed.
- `npm audit` was not run (it needs network access).
- Live provider integrations and the production host were not touched.

## Commits made
None. No P0 or P1 findings.

Final re-run: `vue-tsc --noEmit` exit 0; `vite build` "built in 5.74s", exit 0; `php test/disk.php` and `php test/database.php` printed PASS.


## Pass 2: API (branch `api-hardening`, in progress)

### Owner action table (from `Gateway::owner`, `Owner::handle`, `Projects::handle`; static read)
All actions: POST only, `X-Cloud-Console: 1` required, IP limit 120/min. Any request carrying `password`, and `login`, also gets 10/min plus a persisted `Budget` of 30 on `owner-credentials`. Every action except `login` needs a live session (`session` 401). No action returns a secret except the one-time key and code values of `issue`, `rotate`, `application` and `license`.

| Action | Session | Password re-entry | Audit row | Note |
|---|---|---|---|---|
| login | no | yes (plus TOTP) | no | Finding S1 (fixed) |
| sessions, view, disk | yes | no | no (read) | |
| logout, logout-all, disconnect-session | yes | no | no | Finding S1 (fixed) |
| issue, rotate, restore, license, license-policy, application, ai-route, connector, email-settings | yes | yes | yes | |
| revoke | yes | no | yes | Revoking is reversible by issuing a new key |
| backup | yes | no | yes | Replaces the single backup file. Finding S2 |
| create, draft, publish, rollback, notify, withdraw, settings, collection, document, file, user | yes | no | yes | Includes deletes. Finding S3 |
| disk-settings | yes | no | yes (own row) | Own `version` check |

- S1 (P2, fixed): owner login, failed login, logout, logout-all and disconnect-session now write audit rows with no project (kept 90 days, shown in every project's Activity with Arabic labels). `test/owner.php` passes and fails when `Owner.php` is reverted.
- S2 (P2): `backup` silently overwrites the only backup file. Open.
- S3 (P2): destructive deletes of documents, files and users, and `settings` (which can disable an environment and wipe tokens), need only a session. The UI adds typed confirmation in prod. For one owner behind TOTP this is acceptable. Open.

### Fixed in this pass
- F1 (P1 per the hardening spec): restore replaced the live data file with no way back. It now first snapshots the live file to `<id>.prerestore.backup` (one slot) and the integrity-checks it. Commit 876355c. Evidence: `test/database.php` asserts the safety copy has the same document count and revision sum as live data before restore; the test fails when the change is reverted and passes with it.
- F2: password hashing now goes through `Passwords` (Argon2id when this PHP has it, otherwise bcrypt cost 12), rehashes on login, and an unknown account runs a decoy `password_verify`, which removes a timing difference. Commit a5c3eb0. Evidence: `test/passwords.php` passes; its rehash assertion fails when `Identity.php` is reverted. This PHP build has no Argon2id, so the host's availability is unknown. The owner password hash in `owner.php` is not rehashed automatically; re-run `tools/init.php` or change it by hand to upgrade it.
- F3: Arabic messages, noindex, robots.txt, HSTS, `.user.ini` (see findings R1 to R3).

### Not done yet in pass 2
Runtime route table, TypeScript-versus-PHP type comparison, API header check with `curl -I` (the local PHP server ignores `.htaccess`, so the new rules are unproven until the host), deep read of Licensing, Objects, Ai, Email and the Dart SDK, `composer audit` (owner command: `cd api.almhdy24.com && composer audit`; panel: `cd panel.almhdy24.com && npm audit --omit=dev`). See `docs/HANDOFF.md` for the ordered remainder.


### Pass 2 additions (later in the same branch)
- F4 (fixed): owner password hash is upgraded on login; test fails when reverted.
- F5 (fixed, P1): backups kept three with a restore-by-digest choice; the single backup file is no longer overwritten silently.
- F6 (fixed, P1): deleting a stored file needs the owner password server-side; console dialog sends it.
- F7 (fixed, P1): refresh-token reuse was not detected (a spent token just returned 401). Now reuse after 30 s revokes the account's sessions. Evidence: `test/passwords.php`.
- F8 (fixed, P1): no self-service account deletion for app users. Added `auth/delete-account` that removes documents and local files first. R2 objects are not removed (documented).
- F9 (fixed): password reset and verification had no test; now covered (single use, expiry, wrong purpose, sessions end after reset).
- F10 (fixed): stale document edits gave no hint of the stored revision; the envelope now carries `details`.
- F11 (found by second check): the Dart SDK zip omitted the new accounts file. Fixed in `tools/package.py`.
- Reads this pass: Gateway app routes, `Data::files`, `Ai`, `Meter`, `Identity`, `SqliteDatabase::documents`, `Budget`. Findings kept open (P2/P1, in GAP-ANALYSIS): 1 MiB file limit, equality-only queries, no idempotency keys, AI caps per app only, login throttling per IP only.
- Still not read: `Licensing`, `Objects`, `TransactionalMail`, `ResendWebhook` bodies. Runtime route table is in `docs/API.md` (scopes, limits) without per-route body caps beyond the global 96 KiB JSON and 1 MiB file.


## Pass 3: retries, limits and capabilities (api-hardening)

No new P0 or P1 found in the deep reads of Licensing (redeem is atomic, pins and seats checked, codes hashed), Objects (every query filters by project, app and subject; `server` keys stay inside their app), Ai (size, route and budget caps, secret never logged) and ResendWebhook (HMAC with timestamp window, replay table). Fixed or added: refresh-reuse test now fails only on the logic; R2 objects removed with the account and queued on failure (never dropped); per-person and per-app ceilings and real `Retry-After`; idempotency keys (an upload key is bound to the file content, found while testing); per-service body limits; TS types made nullable where the API returns null. Verification: every new test was run with its change reverted and failed on its own assertion; the Python suites and `race.php` ran against a temporary server that was stopped by pid; release zips checked a second way (zip listing and hash of panel files against `dist/`).

Open P2: S2, S3 (unchanged); login throttling per account is still per IP only.
