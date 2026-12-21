# Findings

Only what was verified in the code is listed. Severity: Critical, High, Medium, Low, Info. Status: **fixed** (commit on
`audit/fixes`), **open**, **needs runtime check**. Coverage is partial (`COVERAGE.md`): a file not listed there as reviewed
may still hold findings. No secrets were found in any file that was read; no secret scan of git history was run (you told me
all keys were rotated).

## Summary

| Severity | Count | Fixed | Open | Needs runtime check |
|---|---|---|---|---|
| Critical | 0 | 0 | 0 | 0 |
| High | 1 | 1 | 0 | 0 |
| Medium | 4 | 1 | 2 | 1 |
| Low | 6 | 0 | 5 | 1 |
| Info | 6 | 0 | 6 | 0 |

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
- **Status:** open (feature). Needs a download route (owner session + password) or a copy job to R2. Until then copy `writable/cloud/` off the host (documented in `DEPLOY_NOTES.md`).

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
- **Status:** open. Suggested: add `push-send` for audience `all` to the password list.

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

## Info

- **I-01 Auth is sound where read.** Keys are stored only as `sha256("app/<slug>\0<key>")`, looked up by `(pid, digest)`, so environment isolation holds (`test/environments.php` proves a prod key fails in dev). Owner: password (bcrypt/argon check) plus TOTP with step replay protection, hashed session tokens, `__Host-` cookie, idle and absolute expiry. Refresh tokens rotate with reuse detection (`Identity.php`).
- **I-02 No dangerous sinks found:** no `eval`, `exec`, `unserialize`, dynamic `include`, `v-html`, `innerHTML` in `api.almhdy24.com/app`, `public`, `tools` or the console. SQL is prepared; the only interpolated fragments are fixed `WHERE` templates built from constants (`PushAdmin::where`).
- **I-03 Outbound calls** go through `ProviderHttp::guard` (HTTPS, fixed host list, no redirects, bounded body and time); no SSRF path found.
- **I-04 Provider secrets** are sealed with AES-256-GCM, key derived by HKDF from the owner `sign` secret, bound to `pid/service` (`Connectors.php`). Operational note: rotating `sign` makes every sealed connector unreadable; re-enter them after a rotation.
- **I-05 Day boundary:** usage counters use UTC (`Meter.php:12`) and the console says so ("Counted per day in UTC"). Khartoum is UTC+2, so "today" in the console rolls over at 02:00 local time.
- **I-06 Branch reviews (not merged):** `fix/gateway-cors`: the only origin ever echoed is the exact panel origin, credentials only with it, no wildcard (`Gateway.php::cors`, `panelCors`); needs `docs/CORS_TEST_PLAN.md` run on a server. `feat/admin-remove-trials`: removes pages only, no server change. `feat/lab` (`lab/server.js`): loopback only, Host and Origin checks, catalog-restricted routes, DNS result pinned to a public IPv4, Production mode needs unlock and the App ID typed; residual risk is that another app on the same phone can call the loopback port with a forged `Origin` (it holds no credentials of its own).

## Missing features (see `GAP_ANALYSIS.md`)

App delete (done, F-01), per-app push credentials (F-04), key delete (only revoke exists), per-installation block, in-app message edit, admin roles, full audit log viewer and exports other than feedback.
