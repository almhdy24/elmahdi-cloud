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
| R1 | P2 | Messages | `panel/src/messages.ts` | Console-relevant codes have no Arabic text: `not_found`, `project_limit`, `backup_failed`, `restore_failed`, `checksum_mismatch`, `backup_exists`, `unknown_action`. The user sees the generic "تعذر تنفيذ الطلب" plus the raw code. | Python regex diff of PHP codes against `messages.ts`/`api.ts` keys; `api.ts:74-75` shows the fallback. | Add the Arabic strings. | open |
| R2 | P2 | Panel headers | `panel/static/.htaccess` | No `noindex` (no `X-Robots-Tag`, no robots.txt). The API `robots.txt` is `Disallow:` (allow all). | `.htaccess` read; `static/` has no robots.txt. | Add `Header set X-Robots-Tag "noindex, nofollow"`. | open |
| R3 | P2 | Hosting | repo | No `.user.ini` is shipped. The API forces `display_errors=0` only through `Config/Boot/production.php`, which loads when `CI_ENVIRONMENT` is unset or `production`. That default holds, but a host that sets `CI_ENVIRONMENT=development` would show traces. | `Boot.php:233-237` defaults to `production`; `production.php:15`. | Owner check on the host (below). | open |
| R4 | P2 | Usage UI | `Usage.vue` `trend` | With an empty history, `Math.min()` is `Infinity` and the sparkline points become `NaN`. Partial scans are never written to history, so a first scan that is always partial gives no history. | Code read (`Usage.vue:19-23`). | Guard `values.length` before computing. | open |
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
