# Final review (branch `final-review`, from `ui-polish`, baseline b15bfba)

Reviewer: Claude Code (independent). Method per claim: two independent checks, both recorded.

## Findings

| ID | Sev | Where | Evidence | Fix | Status |
|----|-----|-------|----------|-----|--------|
| F1 | P1 | `panel/src/api.ts` `request()` | A 200 reply whose body is JSON `null` (or any non-object) threw `Cannot read properties of null (reading 'ok')`, and `refresh()` stored that raw English text in `error`. Harness case "JSON null on 200" fails on the old code. | `request()` treats any non-object body as an empty envelope and requires `ok===true`; `refresh()` stores `friendly(e)` | fixed |
| F2 | P2 | `api.ts` `request()` | 429 ignored `Retry-After` (console said "wait a minute" whatever the server said); 5xx/413 from a proxy with an HTML body showed the generic text with a raw `HTTP 503` code. | status-to-code map; 429 prints the seconds from the header or `details.retry_after` | fixed |
| F3 | P2 | `panel/src/messages.ts` | 17 codes the owner routes can raise had no Arabic text (`unknown_project`, `unknown_key`, `unknown_revision`, `unknown_collection`, `invalid_flags`, `invalid_secret`, `store_missing`, `invalid_store`, `provider_*`, `curl_unavailable`, `mail_failed`, `too_large`, `disabled`...). The owner saw "تعذر تنفيذ الطلب" plus a raw code. | Arabic strings added; harness now scans the PHP sources and fails on a new code without a message (app-only codes are an explicit list) | fixed |
| F4 | P1 | `Resources.vue:49,56`, `Usage.vue:71`, `Overview.vue:32` (+`format.ts`) | The server treats a quota of 0 as "nothing allowed": `Data.php:38` (`local_mb`), `Objects.php:31` (`storage_mb`), `Meter::reserve` (`ai_daily`, `mail_daily`), and AI budget check `cost+estimate<=ai_budget`. The console printed `0` as "· بدون حد" (no limit), so an owner who left R2 at 0 MB saw "unlimited" while every upload failed with `quota`. Harness cases "zero quota on storage/objects" fail on the old code. | `formatQty`/`qtyBytes` get an optional `'blocked'` mode (additive) that prints "غير مسموح (الحد صفر)"; used for local, R2 and AI budget; the Apps form labels say "0 = معطّل" | fixed |
| F5 | P2 | `Projects.php` `handle` | `owner/health` resolved a project first, so on an empty control database (first run) it failed with `invalid_id`. `test/owner.php` now asserts it works with no project (failed before). | health handled before project resolution | fixed |
| F6 | P2 | `api.ts` `View.projects` | Typed as full `Project[]`; the API sends only `project,env,name` | type narrowed to a `Pick` | fixed |
| F7 | P1 | `Flags.php` `gate`, `resolve` | PHP `version_compare("2.0","2.0.0","<")` is true. An app reporting `2.0` was told `update_required` when `min_version` was `2.0.0`, and a rule with `min 1.5.0` skipped `1.5`, `max 2.0` skipped `2.0.0`. Forced update blocks the app, so the owner could lock their own users out with a correct setting. `test/flags.php` new assertions fail on the old code. | `Flags::older()` pads both versions to four numbers before comparing | fixed |
| F8 | P2 | `Gateway.php` | `X-Powered-By: PHP/x` was sent on API replies (the host's `expose_php` is outside our control). | `header_remove` in `run`, `health`, `missing`; checked with `curl -i` against the temporary server | fixed |

## Open findings (not fixed, with reason)

| ID | Sev | Where | Evidence | Why not fixed | Status |
|----|-----|-------|----------|---------------|--------|
| O1 | P2 | `Gateway::owner`, `Budget` | Every login attempt (and every request carrying `password`) counts against a global `owner-credentials` budget of 30 per minute, shared by all IPs. Someone sending 31 requests a minute from anywhere keeps the owner's login at 429 while they do it. Brute force needs the password first (checked before the TOTP), and bcrypt/argon2 plus the 6-digit step make 30 per minute safe; the cost is availability, not secrecy. | One owner; a lockout lasts only while the traffic lasts. Per-IP only would remove the lockout but allow distributed guessing. Mitigation if it ever happens: block the IP in Plesk, or wait a minute. Left as designed. | open (accepted) |
| O2 | P2 | `Gateway::appClient` auth, `mail-total` | `request-reset` and `request-verification` count against a global budget of 6 mails a minute before the account is looked up, so one script can delay everyone's reset mail. | Personal scale; the per-IP 12/min identity limit applies first. | open (accepted) |
| O3 | P2 | `Objects::put` | A failed PUT leaves a `pending` row that counts against the app's R2 quota until someone deletes it (allowed after 60 s). | Documented design ("a timeout can mean the object exists"); the app can list and delete it. | open (accepted) |
| O4 | P2 | `public/.htaccess` | The stock CodeIgniter trailing-slash rule `RewriteRule ^ %1 [L,R=301]` can redirect `//host/` style paths. The API answers JSON only and has no cookies on that path, so impact is nil. | Cannot be tested here (`php -S` ignores `.htaccess`). Owner check below. | open (accepted) |
| O5 | P2 | `Identity` reset | After a successful reset, other still-valid reset codes (15 min) keep working. | Needs mailbox access to exploit. | open (accepted) |
| O6 | P2 | Owner actions `settings`, `document`, `user` | Destructive without password (S3 from the earlier report). The console asks for a typed confirmation in prod. | Unchanged decision for one owner behind TOTP. | open (accepted) |

## Owner checklist for the real host and a phone browser (step 6)

Nothing below was run against production. Do these in order; stop at the first failure. Replace the domains if yours differ.

### A. Before first use (desktop or Termux with network)
1. In Plesk, set the **document root** of `api.almhdy24.com` to the `public/` folder of the API zip, so `writable/`, `app/`, `vendor/` and `owner.php` sit above it. Run `php preflight.php` from the API root (the PHP you will serve with); every line must say PASS.
2. `curl -sI https://api.almhdy24.com/api/v1/health` must show: `X-Robots-Tag: noindex, nofollow`, `X-Content-Type-Options: nosniff`, `Strict-Transport-Security`, `Cache-Control: no-store`. It must **not** show `X-Powered-By` (the code removes it; if it appears, set `expose_php=Off` in Plesk). If the first three are missing, `mod_headers` is not active for this domain.
3. Files that must not download. Each of these must answer 403 or 404, never 200:
   `curl -s -o /dev/null -w '%{http_code}\n' https://api.almhdy24.com/.user.ini` and the same for `/.env`, `/writable/`, `/writable/cloud/owner.php`, `/anything.sqlite`, `/anything.log`, `/anything.backup`, `/composer.json`, and `https://panel.almhdy24.com/.htaccess`.
4. `curl -sI https://panel.almhdy24.com/` must show the CSP, `X-Frame-Options`, `Referrer-Policy`, `nosniff` and `X-Robots-Tag`.
5. **display_errors**. Plesk currently has it ON. Turn it off for both domains (PHP Settings), then check from outside: `curl -s https://api.almhdy24.com/api/v1/owner/zzz` must return JSON only, no HTML. Then, signed in, open Overview: the health card must not list "عرض أخطاء PHP مفعّل" (that line is `display_errors_on`).
6. Trailing-slash redirect (finding O4): `curl -sI 'https://api.almhdy24.com//example.org/'` must **not** answer `Location: //example.org`. If it does, tell me; it is harmless for this JSON API but should be tightened.
7. `open_basedir` is `{WEBSPACEROOT}/:{TMP}/`: confirm `writable/cloud/` is inside the webspace (it is) and mode 0700, readable by the PHP user only.
8. Open the console on the phone, sign in (password + current 6-digit code). Wrong code twice: the message must be Arabic ("تحقق من كلمة المرور واستخدم رمزاً جديداً"), never English.

### B. Concurrency and locks (flock)
9. Two phones, or two tabs: tap "تحديث" on Usage in both at the same moment. One shows the measurement; the other may say "قياس المساحة جارٍ بالفعل" (that is `disk_busy`, correct). Nothing may say "database is locked" or show English.
10. While a measurement runs, open another page. It must load (shared lock). Do the first backup **not** during a measurement.
11. `restore` takes the exclusive lock and fails with "الخادم مشغول. أعد المحاولة." if any other request holds the shared lock. If that happens, wait 30 seconds and retry.

### C. Mail
12. Providers → Resend: save the key (it is never shown again), then Email → pick an app → provider Resend → save. From a **server** key send one real message to an address you own (`mail` route with a fresh `request_id`). The Email page must show it as "قُبلت للإرسال", then "سُلّمت" once the Resend webhook is configured and `resend-webhook` has the `whsec_` secret.
13. SMTP: create `.env` in the API root (above `public/`, never in the repo or a zip) with `email.protocol=smtp`, `email.SMTPHost`, `email.SMTPUser`, `email.SMTPPass`, `email.fromEmail`, and either `email.SMTPPort=465` + `email.SMTPCrypto=ssl` or `587` + `tls` (any other combination is refused as `mail_not_configured`). Keep `.env` mode 0600. Send one message the same way. A wrong password must show "تعذّر إرسال البريد", not a transcript.
14. Ask for a password reset from a test app account: the message must arrive once, the code must work once, a second use must fail.

### D. R2
15. Providers → R2: account id (32 hex), bucket, access key, secret. Give one app `objects.*` and a non-zero R2 quota (Apps → manage; **0 means not allowed**, the console now says so). From the app upload a small PNG, list it, download it (checksum is verified server side), delete it. In Cloudflare, confirm the object appeared under `ec/<project id>/<app>/` and disappeared after delete.
16. Delete a test account that has an R2 object: the object must disappear within a minute; if R2 is down it stays queued (`remote_cleanup`) and is retried at most daily.

### E. Backup and restore rehearsal (do it on `test`, not `prod`)
17. Activity → إنشاء نسخة احتياطية. Add a document. Create a second backup. Pause the environment (Settings). Restore the **first** backup (digest button, password). Resume. The document you added after must be gone; the "ما قبل الاستعادة" safety copy now exists as `<id>.prerestore.backup` on disk (not shown in the console yet; copy it out through Plesk file manager if you need it). Users stay as they were (passwords and suspensions are kept, sessions end).
18. Make 4 backups: the reply must say the oldest was dropped.
19. Download nothing from the web: `.backup` files are denied by `.htaccess` (step 3).

### F. Disk budget
20. Usage → ميزانية الاستضافة: enter your Plesk quota in MiB and any external usage (mail, other sites). Compare the "المحلي" total with Plesk's disk usage page; the console only measures the platform's own files, so expect it to be lower, never higher.

### G. Phone browser (360 px, Chrome or Firefox)
21. No sideways scroll on Overview, Keys, Config, Auth, Usage, Apps. Bottom tabs and the scope sheet open and close; Esc/back closes dialogs; focus returns to the button that opened them.
22. Apps → set `الذكاء الاصطناعي 0`: the Overview card and the Usage page must say "غير مسموح (الحد صفر)", never "بدون حد".
23. Config: set `min_version` to `2.0.0`, publish, then from an app with version `2.0` call `config`: `update_required` must be false (fixed in this review).
24. Turn Wi-Fi off and press any save: an Arabic network message appears and typed values stay. Let the session expire in another tab, then save: the re-login dialog keeps the fields.

## Final verification (step 7), each claim with two methods

| Claim | Method 1 | Method 2 |
|---|---|---|
| Panel type-checks | `node node_modules/vue-tsc/bin/vue-tsc.js --noEmit`, exit 0 | `vite build` (same sources) built 33 files in 5.9 s |
| UI harness: 2156 checks, 0 failures, incl. 1887 hostile renders over 111 variants, request() failure shapes, PHP error-code scan, scope scan | `node test/ui/run.mjs` | each new check was shown to **fail** with `src` stashed (39, 5 and 1 failures respectively) and pass after restore |
| PHP tests (14 files incl. new `meter.php`, `environments.php`, extended `flags.php`, `owner.php`) | each printed PASS in one loop | `race.php` run a second time on its own: PASS |
| Python suites `api`, `platform`, `storage`, `licenses` | run against a temporary `php -S` (18789, then 8789 for the Dart SDK live step, which hardcodes 8789); all PASS | the PHP tests above cover the same logic without a server; server stopped by pid, the owner's 8788 API and 8787 Vite still answered 200 |
| Dart SDK | `dart run test/{app,auth,storage}.dart` PASS, plus `licenses.py` live step | `dart analyze`: no issues |
| `dist/` equals the panel zip | per-file SHA-256: 33 = 33, equal | `unzip` to a temp dir and `diff -r` against `dist/`: identical |
| Release zips | `sha256sum -c SHA256SUMS`: three OK; rebuilt twice with the same result | zip listings: no `.env`, `.sqlite`, `writable/cloud`, `owner.php` data, maps, tests or `private/`; API zip has `public/.user.ini` |
| Error envelope leaks nothing | `curl` of no-header, wrong-origin, no-origin, text/plain, malformed and 200 KB bodies: short JSON codes only | the temporary server's stderr log had zero `Fatal`, `Warning` or `Stack trace` lines |
| CSRF and CORS | wrong or missing Origin gives `origin` 403; missing `X-Cloud-Console` gives `request` 403; preflight allows only the panel origin with credentials | read of `Gateway::cors` and `owner` (origin must equal the panel origin even for the preflight) |

## Fix list (commits on `final-review`)
F1 to F3 `request()` and Arabic codes; hostile-data fixes (dates, null metrics); F4 zero quotas; F5 health before first project; F6 project type; F7 version comparison; F8 `X-Powered-By`; remaining English labels; withdraw danger tone; restore dialog text; scope hints for all 15 scopes (the owner asked whether every scope such as `crash.write` and `events.write` appears in the UI: they all do, via Apps and Keys, and now each has an Arabic hint).

## Not verified here
Real host headers and `.htaccess` (php -S ignores it), `display_errors` on Plesk, flock under real FastCGI concurrency, real mail, R2, a phone browser, 360 px layout and contrast (contrast figures are the earlier computed ones). They are the checklist above.
