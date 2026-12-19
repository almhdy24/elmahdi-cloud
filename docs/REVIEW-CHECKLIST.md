# Review checklist: for Claude Code

Purpose: after Codex finishes, verify that the console and API are **safe, logically correct, well ordered, and appropriate for one owner's personal use**, then fix what is wrong.

Severity:
- **P0**: can leak a secret, bypass owner auth, lose or corrupt data, lock the owner out, or silently do the wrong destructive thing.
- **P1**: wrong behaviour, a broken flow, a misleading number or label, a missing server-side check that the UI only pretends to enforce.
- **P2**: polish, duplication, naming, documentation drift.

Do not flag: multi-tenant isolation beyond what the code claims, compliance regimes, horizontal scale, i18n, browser support beyond current evergreen mobile browsers.

## 0. How to work

1. Read `AGENTS.md`, `docs/HANDOFF.md`, the two specs. Note what is *claimed* done.
2. Static first: `git log --oneline main..HEAD`, `git diff --stat main...HEAD`, then read the diff area by area. `npm run check`, `npm run build`, `php -l` on touched PHP, targeted PHPUnit for touched areas.
3. **No browsers, Playwright or emulators** (device limit). Anything that needs a real browser goes in the report under "Owner manual checks".
4. Write findings to `docs/REVIEW-REPORT.md` as you go (format at the end). Fix P0 then P1 in separate small commits after the list is written.
5. **Double check the Double check**: for every item you mark "verified", re-verify by a second independent method (another command, or re-read the exact lines) and confirm the check really exercised what you claim. Record both methods.

## 1. Security

### 1.1 Owner authentication and session
- Login requires password **and** TOTP; both checked server-side; no user-enumeration differences in messages or timing that matter for one owner.
- Rate limiting / lockout on login and on password re-confirmation (dialogs that send `password`). Limits survive restarts (not memory-only).
- TOTP: replay window handled (a used code cannot be reused), time skew tolerance small.
- "Remember this device 30 days": what exactly is remembered, cookie flags (`HttpOnly`, `Secure`, `SameSite`), server-side revocation, rotation on password change. Decide whether 30 days is acceptable for personal use and say so.
- `logout`, `logout-all`, `disconnect-session` really invalidate server-side, not only client-side.
- Session fixation and cookie scope: the console origin and API origin; confirm which cookies cross.

### 1.2 Request protection
- Owner endpoints are POST-only and require the custom header the console sends (`X-Cloud-Console`) **and** a CORS policy that allows exactly the panel origin with credentials (no `*`, no reflected origin).
- Every owner action checks the owner gate **inside the action**, not only at a router/filter level. Make a table: action name, gate, extra password required (yes/no). Look for actions that mutate state without password where the UI implies protection.
- CSRF reasoning written down: why a cross-site POST cannot succeed.
- Body size limits enforced in code (not relying on `post_max_size` 50M). JSON depth and size limits.

### 1.3 Secrets
- Provider credentials (R2, Resend, OpenAI, Gemini, webhook signing): stored encrypted or at least outside the web root with tight permissions; never returned by any API response, never logged. Grep responses of `view` for secret-looking fields.
- API keys: only digests stored; shown once; rotation and revocation actually take effect immediately on the runtime path.
- Backup/snapshot files contain identity data: location is not web-served, permissions are tight, and the restore path verifies the digest before replacing anything.
- Logs: no request bodies, no `Authorization`, no cookies, no signed URLs (query signatures), no one-time codes.
- No secrets in the repo, in `release/*.zip`, in `dist/`, or in test fixtures that look real.

### 1.4 Injection and unsafe input
- All SQL parameterised. Where identifiers (collection names, field names, index names) are interpolated, they are validated against a strict whitelist regex and quoted, never concatenated raw.
- Storage paths: user-supplied names/folders never become filesystem paths; no traversal; uploads validated by content, not extension; size and pixel limits enforced server-side.
- Outbound requests (providers, webhooks, R2): fixed hosts or validated; no user-controlled URL fetch (SSRF); TLS verification on.
- Email: no header injection (CR/LF in subject/to/from), template variables escaped, sender restricted.
- Panel: no `v-html`, no `innerHTML`, no `eval`. `localStorage` holds nothing sensitive (only `cloud.last`). URLs built from route params are validated (project/env slug regex).

### 1.5 Transport and headers (panel and API)
- HTTPS only; HSTS if the host allows. Panel `.htaccess` sets: `Content-Security-Policy` (default `'self'`, `connect-src 'self' https://api.almhdy24.com`, `frame-ancestors 'none'`, fonts/styles `'self'`), `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, and the panel is `noindex` (robots + header).
- Directory listing off. `writable/`, private storage dirs, `.env`, `.user.ini`, `*.sqlite`, backups, `vendor/` not reachable by URL. **Test with `curl -I` against the local PHP demo and read the rules in `.htaccess` for the real host; state which you verified.**

### 1.6 Production PHP settings (from the Plesk screenshot)
- `display_errors` is **on** on the host. Verify the app forces it off in production, and that the release includes a way to set it off at PHP level (Plesk setting or a `.user.ini` that is denied from web access). A stack trace must never reach a client.
- Confirm no code path calls a disabled function: `exec`, `shell_exec`, `system`, `passthru`, `popen`, `proc_open`, `proc_nice`, `pcntl_exec`, `opcache_get_status`. Grep both `app/` and `vendor/` entry paths that are actually used.
- Confirm all file reads/writes stay inside `open_basedir` (webspace + tmp).
- `session.save_path` is shared `/tmp`: confirm nothing sensitive depends on PHP sessions.

### 1.7 Dependencies
- `npm audit --omit=dev` and `npm ls --omit=dev` (only `vue`, `vue-router` expected). `composer audit` if available. Report, do not auto-upgrade.

## 2. Logic

- **Server enforces what the UI shows.** For each limit shown in the console (app daily quota, local MB quota, storage quota, seat counts, registration open/closed, service enabled/disabled, scopes), find the server-side check and its test. UI-only limits are P1.
- **Concurrency**: `version` (environment version) and document `revision` checks: stale writes return 412/409 and the UI recovers. Idempotency keys behave as documented.
- **Isolation**: data of one environment/app is not readable via another environment's key; `share_data` / `share_auth` flags do exactly what the labels say (the UI hint says "مشترك ضمن الـ Environment" vs "خاص بهذا الـ App").
- **Scopes**: each runtime route requires the scope the docs claim; a public key cannot call server-only routes and vice versa.
- **Licenses**: seats, device binding modes (device/account/combined), hardware modes (off/required/pinned), expiry boundaries (UTC, off-by-one day), revoke effect, code expiry, release of a device, extend. Property-test or table-test the boundaries.
- **Backups**: backup then restore round trip; restore requires paused environment, matching digest, password; sessions revoked; what is and is not restored matches the UI text ("تبقى إعدادات Project وتراخيصه وملفات R2 خارج النسخة").
- **Quota maths** are consistent between API and UI (MiB vs MB, UTC day boundaries, estimated AI cost units: `usd()` divides micro-dollars).
- **Error codes**: every `code` the PHP can return to the console has an Arabic message in `messages.ts` or in the `Object.assign(errors, ...)` block of `api.ts`. Write a small script that greps PHP for codes and diffs against both lists; report the gap.
- **Types vs server**: compare the TS `View`/`App`/`License`/... interfaces with the real JSON from the PHP (read the controller). Report fields typed but never sent and vice versa.
- **State handling in the UI** (from the redesign): after every mutation the page keeps its state; forms initialised from view data re-sync; the session-expired dialog does not lose input; route params validated; legacy `#/section` links redirect.
- **Dialog tiers**: every destructive action uses `tone="danger"` with a specific verb; typed confirmation only in prod for the listed tier-3 actions; nothing says "حفظ" for a delete/revoke/restore.
- **One-time secrets**: cannot be lost by Esc/backdrop; cleared on close and on route change; never written to `localStorage`, URL, or logs.
- **Disk usage**: category sums equal file sizes within rounding; partial/estimate flags honest; `owner/disk` is owner-gated; response has no absolute paths; budget settings validated; measurement bounded by the 5 second budget; not triggered on every `view`.

## 3. Structure and order

- Layout matches `AGENTS.md`; no dead files (duplicate `Providers.vue`-style leftovers), no unused exports (`rg` each exported name), no unused routes or nav items, no commented-out code.
- Router: every `pages` entry maps to a file; `titles` and nav groups agree; `Resources.vue` branching still correct after the Activity/Usage changes.
- Shared components: compare their public props before/after the redesign (`git diff main -- src/components`); confirm none were removed or renamed and that all 15 pages still compile (`npm run check`).
- API docs and README describe the real behaviour (routes, actions, error codes, limits). Flag drift.
- Release packaging: `release/*.zip` contain only what should ship (built `dist/`, API code, SDK), no `.env`, tests, logs, `.git`, `node_modules`, source maps unless intended. Verify with `unzip -l` and checksums; confirm `panel` zip is built from the current commit (rebuild and compare file lists/hashes).
- Naming, file size, and the dense one-line style: note it; do not reformat unless Phase 7 was done.
- Versions: panel `package.json`, API version constant, SDK version, docs: consistent.

## 4. Personal-use fit

- Defaults are safe: new environments start `test`; registration closed by default; services off until enabled; quotas conservative; no key with broader scopes than the preset.
- Lock-out recovery exists and is documented: what to do if the owner pin/TOTP/password is lost (file-level recovery path), and it was actually reasoned through.
- Backup habit: console warns when there is no backup or it is old; digest is visible where restore needs it; a restore rehearsal is described in docs.
- Remove or hide what a single owner does not need *only if* it adds risk or confusion; otherwise leave it. List candidates (for example AI gateway, analytics) with one line each; do not delete features in this review.
- Costs: anything that can spend money (AI gateway, Resend sends) has a server-side cap, not only a UI display.
- Mobile: layout works at 360px by reading the CSS (no browser): no horizontal overflow sources, tap targets, bottom bar not covering content (padding-bottom), dialogs reachable with the keyboard open (`dvh`).

## 5. Hosting compatibility checklist (cannot be fully proven locally)

Produce a list for the owner to run on the real host, each with the exact command or click path and the expected result:
- PHP version, SAPI (FastCGI), `sqlite3` extension with `openBlob` and backup API, `fileinfo`, `bcmath`, `curl`, `mbstring`.
- `flock` works on the storage directory; SQLite journal mode and busy timeout behave under two simultaneous requests.
- `writable/cloud/` (or its equivalent) is outside the web root or denied, permissions 0700, writable by the PHP user.
- `display_errors` is off for the API and panel domains.
- `curl -I` shows the security headers; `.env`, `.user.ini`, `.sqlite`, `/writable/` return 403/404.
- Mail transport actually delivers a test message to a controlled address (Resend and SMTP).
- Free disk space and the owner-entered budget in the Usage page.

## 6. Report format: `docs/REVIEW-REPORT.md`

```
# Review report
Commit reviewed: <sha>   Date: <date>   Reviewer: Claude Code

## Summary
<5 lines: overall verdict, counts per severity, biggest risk>

## Findings
| ID | Sev | Area | Where (file:line) | What is wrong | Evidence | Fix | Status |
|----|-----|------|-------------------|---------------|----------|-----|--------|

## Verified OK (with two methods each)
| Claim | Method 1 | Method 2 |

## Owner manual checks (need a real browser or the real host)
- [ ] ...

## Not reviewed / limits
<what you could not check and why>
```

Finish by listing the commits you made (one per fix) and re-running `npm run check`, `npm run build` and the targeted tests once more, recording the outputs' last lines.
