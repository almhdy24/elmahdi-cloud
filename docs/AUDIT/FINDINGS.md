# Findings

Only what was verified in the code is listed. Severity: Critical, High, Medium, Low, Info. Status: **fixed** (commit on
`audit/fixes`), **open**, **needs runtime check**. Coverage is in `COVERAGE.md`: a file not marked `reviewed` there may still hold
findings. No secret value was found in any file that was read, and none in the scan of the whole git history (all 249 commits, every
branch; see "Scans" at the end).

## Summary

| Severity | Count | Fixed | Open | Needs runtime check |
|---|---|---|---|---|
| Critical | 0 | 0 | 0 | 0 |
| High | 1 | 1 | 0 | 0 |
| Medium | 6 | 2 | 3 | 1 |
| Low | 11 | 3 | 7 | 1 |
| Info | 10 | 1 | 9 | 0 |

## High

### F-01 No way to archive or delete an app (missing feature, data hygiene)
- **Where:** `Projects.php` (no action), `Platform.php::saveApp` (only `enabled`), `panel.almhdy24.com/src/pages/Apps.vue` (Edit only).
- **Scenario:** a retired app keeps live keys, devices, push tokens and feedback forever; the only control is "Disable app", which answers `unknown_app` 404, indistinguishable from a typo, and leaves keys valid for a re-enable.
- **Fix:** `AppLifecycle.php` (archive, restore, delete after 7 days, erase with cascade and audit), console buttons, `test/app-lifecycle.php`. Rules: `APP_LIFECYCLE.md`.
- **Status:** fixed (commits `api: app lifecycle`, `console: archive, restore, delete and erase an app`, `api: erase also removes an app's attributed files`).

## Medium

### F-02 One new event name over the daily cap dropped the whole batch (data loss)
- **Where:** `Meter.php::events` (was lines 56-61 on main): every name was counted inside one transaction and `Fault::check($row['n']<=40,'event_limit',429)` rolled the whole call back.
- **Scenario:** the app sends 25 names in one call; one of them is the 41st distinct name of the day. All 25 are rejected with 429 `event_limit`. `CloudAnalyticsSink` treats that code as final and drops the batch, so 24 valid names are lost, every time a new name appears.
- **Fix:** partial acceptance: known names always count, new names count while there is room, the rest are dropped one by one; a batch where nothing could be counted still answers 429 `event_limit`. The answer gains `dropped` only when something was dropped. `test/meter.php` extended.
- **Status:** fixed (commit `api: an event batch over the daily name cap keeps its valid names`). Public contract: `accepted` is unchanged for clean batches.

### F-03 Rate limits key on `REMOTE_ADDR`; behind a reverse proxy every client may share one bucket
- **Where:** `Gateway.php:94` (`getIPAddress()`), `Config/App.php:184` (`$proxyIPs = []`).
- **Scenario:** CodeIgniter ignores `X-Forwarded-For` unless the peer is in `proxyIPs`, so the header cannot be spoofed (good). But if Plesk's nginx in front of Apache does not restore the real client address for PHP, `REMOTE_ADDR` is the proxy for all visitors: the per-IP limits (120/min public, 10/min credentials, 12/min identity, 10/min feedback) then count all users together and real users, including the owner at login, get 429.
- **Status:** needs runtime check. Test in `DEPLOY_NOTES.md` (two requests from two networks, compare). No code change: trusting forwarded headers blindly would be worse.

### F-04 FCM credentials are per environment, not per app
- **Where:** `Connectors.php:10` (`SERVICES`, row key `(pid, service)`), `PushAdmin.php:293` and `:458` (`credential($this->project['id'])`).
- **Scenario:** two apps of one environment that belong to different Firebase projects cannot both send: a push for app B signs with app A's service account and FCM answers `fcm_denied` or, worse, targets the wrong project. Waraqatak is the only app today, so nothing is broken now.
- **Status:** open (feature). Needs `connectors` rows keyed by app (`fcm:<slug>`) and a console field; not done because it changes the vault key and every push path.

### F-11 Environment backups live on the same disk as the data (data-loss risk)
- **Where:** `Projects.php::apply` case `backup` writes `<pid>.backup`, `.2.backup`, `.3.backup` next to `<pid>.sqlite`; `view` returns only `created`, `bytes` and `digest`; the console (`pages/Activity.vue`) can create and restore but not download.
- **Scenario:** a full disk, a deleted `writable/cloud` folder or a lost host takes the data and every backup together. Backup and restore themselves are covered by `test/app-backup.php`, `test/feedback.php`, `test/database.php` and `test/audit.php`.
- **Status:** fixed for the data store (commit `api,console: authenticated, streamed backup download with checksum and audit entry`): Activity, Backups, Download asks for the password, the API streams the chosen backup (chosen by its SHA-256, hashed from the open handle it streams, `backup-download` audit row), the console re-checks the SHA-256 before saving. Still manual: console state (keys, licenses, apps, sessions) lives in the control database and is **not** part of these backups; export that database from Plesk and keep `writable/cloud/owner.php` offline (see F-18).

### F-12 Anyone can lock the owner out of the sign-in for as long as they keep sending requests
- **Where:** `Gateway.php:133-136`: every request that is `login` or carries a `password` field spends the per-IP bucket (10/min) and then a **global** bucket `owner-credentials|all` (30/min) before any password is checked. `license-admin/src/security.js` `LoginLimiter` has the same shape (global delay doubles up to 15 min).
- **Scenario:** a script that is not a browser can send `X-Cloud-Console: 1` and the panel `Origin` header itself. Three source addresses sending 10 bad logins a minute keep the global bucket full, so the owner's real login and every password dialog answer 429 until the attacker stops. No data is exposed; it is an availability problem for the one person who must be able to get in.
- **Impact:** the owner cannot sign in during an attack. Password plus a fresh TOTP code is still required, so this is not a way in.
- **Status:** open. Suggested: count only failed attempts in the global bucket, or raise it to 120/min (the password is 28 random characters and the one-time code changes every 30 s, so guessing speed is not the defence). Not changed here because it alters a rate-limit contract that the tests assert.

### F-18 Overwriting `writable/cloud/owner.php` silently breaks every device binding, trial claim and stored provider secret
- **Where:** `owner.php` holds the `sign` secret. `Licensing`, `Trials`, `Feedback` and `Push` store HMACs of installation keys and hardware fingerprints made with it, and `Connectors` seals provider credentials with a key derived from it.
- **Scenario:** extracting a **full** release zip over a live site replaces `owner.php` (the build generates a new password, TOTP secret and `sign` every time). Afterwards no phone matches its license seat, trials restart, feedback and push lose their installation links, and every connector reads as unreadable. Nothing reports an error.
- **Status:** open (process). `docs/DEPLOY-PLESK.md` already says to keep `writable/` and `.env` on upgrades. This audit's API patch zip contains no `owner.php`. Keep an offline copy of `writable/cloud/owner.php` (it is a secret: do not put it in the source archive or in git).

## Low

### F-05 Anyone with the public key can tell which App IDs exist
- **Where:** `Gateway.php:182` resolves the app (`unknown_app` 404) before the key is checked at `:209` (`denied` 403).
- **Scenario:** App IDs are guessable (`waraqatak`); the 404 versus 403 difference confirms existence. No secret is exposed.
- **Fix idea:** return the same `denied` for both. **Status:** open (low value: the APK already contains the App ID).

### F-06 Registration confirms which emails already have an account
- **Where:** `Identity.php:48` (`duplicate` 409). Login and reset do not leak (decoy hash, silent reset).
- **Status:** open (accepted trade-off of most sign-up flows; limited to 15 registrations per minute per project).

### F-07 A stolen owner session can broadcast a push or revoke keys without the password
- **Where:** `Owner.php:117` lists the password-gated actions; `push-send`, `revoke`, `publish`, `rollback`, `notify`, `settings` are session-only. `push-send` needs an `Idempotency-Key` and the console asks for a confirmation and shows the audience size.
- **Scenario:** needs the cookie (`HttpOnly`, `SameSite=Strict`, `__Host-`) plus the `X-Cloud-Console` header from the panel origin, so only an XSS in the panel or a stolen device. Impact: a broadcast notification.
- **Status:** fixed (commit `api,console: ask for the owner password again to push beyond one installation`). A new `push-send` to any audience other than one installation now needs the password again, in the API (`Owner::pushNeedsPassword`) and in the send dialog. A dry run (the audience count), `continue`, `cancel` and a single-installation test stay frictionless. `test/owner.php` covers every audience type and fails without the fix. `revoke`, `publish`, `rollback`, `notify` and `settings` remain session-only (a stolen session can still revoke keys; accepted for one owner).

### F-08 FCM payload has no Android channel, no localization
- **Where:** `Fcm.php:102-121` builds `notification{title,body}` plus `data`; `locale` is stored per device (`Push.php`) but never used.
- **Impact:** every push uses the app's default channel; Arabic and English users get the same text.
- **Status:** open (feature). Needs an app-side channel id first.

### F-09 Push tokens are stored in clear in the control database
- **Where:** `Push.php` schema (`push_devices.token TEXT`). Needed to send; `token_hash` is the lookup key.
- **Impact:** a database leak exposes tokens (useless without the FCM service account, but they identify devices). Console shows only the last 6 characters.
- **Status:** open (accepted for personal use; MySQL access is local to the host).

### F-10 Rate-limit buckets can be filled by many distinct clients
- **Where:** `Budget.php:32` (`count($rows)>256` answers 429 for the whole bucket file).
- **Scenario:** 256 live ids inside one file within 60 s (a distributed flood with crafted ids that hash to one of the 256 files) blocks every other id in that file, including `owner-credentials|all`. Needs many source addresses because each address is limited too.
- **Status:** needs runtime check; open. Mitigation: raise the cap or drop the oldest entry instead of refusing.

### F-13 Permanently deleting an environment left its `app_lifecycle` rows behind
- **Where:** `Trash.php::wipe` listed every console table except `app_lifecycle` (added by F-01).
- **Scenario:** archive an app, delete its environment from Trash: an orphan row stayed keyed by a project id that no longer exists. Harmless to behaviour, but it contradicts "permanent delete removes everything" and the Trash test.
- **Fix:** `app_lifecycle` added to the wipe list; `test/trash.php` now inserts such a row and its existing "no rows left in any table with a pid column" sweep covers it (the test fails without the fix). A script that compares every `CREATE TABLE` with a `pid` column against the wipe list finds no other gap.
- **Status:** fixed.

### F-14 One-time invitation codes are kept in clear in the idempotency table for 24 hours
- **Where:** `Idempotency.php` stores the whole answer of a mutation; `LicenseAdmin` `issue` and `invite` answers contain the activation code (`lic_...`, valid 24 h, stored hashed in `licenses`).
- **Scenario:** a copy of the control database taken in that window shows live codes. The code is only useful until it is redeemed or expires, and a replay needs the same idempotency key.
- **Status:** open (accepted). Replays must return the same code, so it cannot be hashed away.

### F-15 The owner password went into the idempotency hash of `push-purge` (and now `push-send`)
- **Where:** `Gateway.php::owner` passed the whole request body, including `password`, to `Idempotency::run`, which stores `sha256(route + json)` for 24 h.
- **Scenario:** a database copy plus the known structure of the body lets someone test password guesses offline against that SHA-256 (fast hash) instead of bcrypt.
- **Fix:** the password is removed from the body before it is hashed; the work still receives it. (`push-purge` already had this exposure; the F-07 fix would have added a second action.)
- **Status:** fixed (same commit as F-07).

### F-16 The public key alone can use up small daily caps
- **Where:** `Feedback.php` (200 tickets per app per day, 3 files of 1 MiB each, written into the app's data quota), `Crashes.php` (200 reports per day), `Push.php` (5000 devices per app, any 20-character token string).
- **Scenario:** the public key ships inside the APK. Someone who extracts it can fill the day's feedback or crash allowance, fill the device table so a real phone gets `device_limit`, or fill the app's file quota with attachments. Each address is also limited per minute, and the installation key is chosen by the client, so per-installation limits do not stop this.
- **Impact:** real users get 429 or 409 until the next day (or until you purge). No data is read or lost.
- **Status:** open (accepted for personal use). Purge in the console (Notifications, Clean up; Feedback, delete) if it happens.

### F-17 A failed R2 upload leaves a quota reservation that is never cleaned
- **Where:** `Objects.php::put` inserts a `pending` row, then calls R2; if the call fails the row stays `pending`. Only `remote_cleanup` rows are swept.
- **Scenario:** repeated R2 failures slowly consume the app's `storage_mb`; the app can `delete` such a row after 60 seconds, but nothing does it automatically.
- **Status:** open (low volume: one owner, R2 optional). Suggested: sweep `pending` rows older than an hour.

## Info

- **I-01 Auth is sound where read.** Keys are stored only as `sha256("app/<slug>\0<key>")`, looked up by `(pid, digest)`, so environment isolation holds (`test/environments.php` proves a prod key fails in dev). Owner: password (bcrypt/argon check) plus TOTP with step replay protection, hashed session tokens, `__Host-` cookie, idle and absolute expiry. Refresh tokens rotate with reuse detection (`Identity.php`).
- **I-02 No dangerous sinks found:** no `eval`, `exec`, `unserialize`, dynamic `include`, `v-html`, `innerHTML` in `api.almhdy24.com/app`, `public`, `tools` or the console. SQL is prepared; the only interpolated fragments are fixed `WHERE` templates built from constants (`PushAdmin::where`).
- **I-03 Outbound calls** go through `ProviderHttp::guard` (HTTPS, fixed host list, no redirects, bounded body and time); no SSRF path found.
- **I-04 Provider secrets** are sealed with AES-256-GCM, key derived by HKDF from the owner `sign` secret, bound to `pid/service` (`Connectors.php`). Operational note: rotating `sign` makes every sealed connector unreadable; re-enter them after a rotation.
- **I-05 Day boundary:** usage counters use UTC (`Meter.php:12`) and the console says so ("Counted per day in UTC"). Khartoum is UTC+2, so "today" in the console rolls over at 02:00 local time.
- **I-06 Branch reviews (not merged):** `fix/gateway-cors`: the only origin ever echoed is the exact panel origin, credentials only with it, no wildcard (`Gateway.php::cors`, `panelCors`); needs `docs/CORS_TEST_PLAN.md` run on a server. `feat/admin-remove-trials`: removes pages only, no server change. `feat/lab` (`lab/server.js`): loopback only, Host and Origin checks, catalog-restricted routes, DNS result pinned to a public IPv4, Production mode needs unlock and the App ID typed; residual risk is that another app on the same phone can call the loopback port with a forged `Origin` (it holds no credentials of its own).
- **I-07 Ignore rules were thin.** `.gitignore` covered `private/`, `.env`, `writable/`, `dist` and zips but not `.env.*`, `*.sqlite`, `*.backup`, key and keystore files, service-account JSON or `*.log`. Added (commit `chore: ignore .env.* and other secret-bearing file types`); `git ls-files -ci --exclude-standard` shows nothing tracked is affected.
- **I-08 There is no RSA, offline or signed-token licensing.** Licenses are rows checked online by `Licensing::grants`; the only signing secret is the HMAC key `sign` in `owner.php` (F-18). So "private key handling" reduces to protecting that file. A cracked app can skip the check; the server cannot prevent that.
- **I-09 Trial and seat identity is chosen by the client.** The installation key and hardware fingerprint are 64 hex characters the app generates; a determined user can mint new ones and start another trial. The design links up to three identities (installation, hardware, account) to make casual reinstalling useless, which is the realistic goal.
- **I-10 Framework configuration is untouched.** 28 files under `app/Config` are identical (token level) to CodeIgniter's own templates; the six that differ were read. `display_errors` is forced off in `Config/Boot/production.php` and again in `public/.user.ini`; `CI_ENVIRONMENT=production` is written by the release builder.

## Missing features (see `GAP_ANALYSIS.md`)

App delete (done, F-01), per-app push credentials (F-04), key delete (only revoke exists), per-installation block, in-app message edit, admin roles, full audit log viewer and exports other than feedback.

## Scans

- **`composer audit`**: no security advisories. **`npm audit`** (panel, all dependencies): 0 vulnerabilities. `license-admin` and `lab` have no dependencies and no lockfile, so there is nothing to audit. The network was available for these.
- **Git history** (249 commits, every branch, all file versions): patterns for PEM private keys, `"private_key"` service-account JSON, `ecs_`/`ecp_` keys, Google API keys, AWS, GitHub, Resend and Svix secrets, OpenAI-style keys, an `owner.php` `sign` value and a TOTP secret. **One hit, not a secret:** `test/owner.php` (commit 4549c5d) holds `JBSWY3DPEHPK3PXP`, the public RFC demo TOTP seed used as a test fixture. By path, no `.env`, `owner.php`, `*.sqlite`, key, keystore, backup or log file was ever committed; the only matches were `license-admin/.env.example` (placeholders only, values not inspected beyond that), `test/owner.php` and the two `dist-zip/*.sha256` files plus `dist-zip/DEPLOY.md`. Values were never printed.
- **Web exposure** (`public/.htaccess`, root fallback `.htaccess` from `tools/make-plesk-release`, `app/.htaccess`, `writable/.htaccess`): with the documented layout the web root is `public/`, which contains only `index.php`, `.htaccess`, `.user.ini` and `robots.txt`; `.env`, `private/`, `writable/` (logs, SQLite, backups), `app/`, `vendor/`, `composer.*` and `docs/` sit above it. The `.htaccess` also denies `.env*`, `.user.ini` and `*.sqlite|backup|log|sql|bak`. What only the real server can answer is listed in `DEPLOY_NOTES.md` section 6.
