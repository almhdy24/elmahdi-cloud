# API audit (edge cases, MySQL control path, gateway)

Auditor: Claude Code (independent), branch `main`. Earlier findings F1-F8 in `docs/FINAL-REVIEW.md` were not redone.
Method per claim: read the code, then reproduce with a test that fails without the fix (`test/audit.php`, section id = finding id)
or with the gateway smoke (`tools/gateway-smoke`). Drivers: SQLite control database and MariaDB 13.0.2 (temporary, socket only).
MySQL 8 itself was not available; see "Could not verify".

Scale: one owner, a few apps. Multi-tenant and compliance points were not raised.

## Findings

In the Test column, `A<n>` / `§A<n>` are the section ids inside `test/audit.php` (they do not match the finding ids here).

| ID | Area | Sev | Evidence | Fix | Status | Test |
|----|------|-----|----------|-----|--------|------|
| A1 | MySQL control path | P1 | `Owner.php` session list uses `CAST(? AS INTEGER)`. That is a syntax error on MySQL 8 (valid on SQLite and MariaDB), so the owner's "sessions" action would fail with 503 on a MySQL 8 host. `MysqlStore::translate` did not map it. | `translate()` rewrites `AS INTEGER)` to `AS SIGNED)` | fixed | `audit.php` A1; smoke "owner session list" |
| A2 | Input (all text) | P1 | `Fault::text` accepted invalid UTF-8. A multipart file name with bad bytes (a Latin-1 name from a native client) was stored; every later `list` then failed to JSON-encode (503) for that person, and for server keys listing the whole app. | `Fault::text` requires `mb_check_encoding(..., 'UTF-8')` (422 `invalid_input`) | fixed | A2 (fails without the fix) |
| A3 | Backups, change feed | P1 | `restore` swapped in a snapshot whose `changes` table had lower sequence numbers. A client holding cursor N never saw the rollback, and new writes reused sequence numbers it had already passed (silent data divergence for offline sync). | Restore continues the AUTOINCREMENT above the live maximum, re-announces every restored document and writes a tombstone for every document that only existed live | fixed | A3 (fails without the fix); `database.php` still passes |
| A4 | Auth, refresh | P1 | A retry within 30 s of a spent refresh token got a plain 401. Two parallel requests that both found the access token expired (normal on a phone) refreshed at once; the loser was signed out. Same for a lost reply. | Within the 30 s window the answer is a fresh pair (device name empty). After 30 s reuse still revokes every session (`refresh_reuse`). `docs/API.md` and `test/passwords.php` updated | fixed | `passwords.php` (fails without the fix) |
| A5 | Rate limits | P1 | `Budget::check` used `LOCK_NB` and returned 503 `busy` when another PHP worker held the same bucket file for a few microseconds. The per-app and per-user buckets are shared by every request of an app, so parallel requests failed at random. A truncated or corrupt `rate-XX` file made `json_decode(THROW)` fail forever for 1/256 of all clients. | Waits up to 300 ms for the lock; a corrupt file is restarted | fixed | A8 (corrupt file fails without the fix; the lock wait uses a child process holding the lock) |
| A6 | Accounts | P2 | `delete-account` removed the person's documents and files only in the calling app's data store. Apps with `share_auth` share one account but may keep separate data files, so the person's data stayed in the sibling apps, orphaned, after the account was deleted. R2 objects of sibling apps likewise. | `Projects::purgeAccount` clears every sharing app's data store and calls the R2 purge for each | fixed | A4 |
| A7 | Flags | P2 | A number flag of `1e999` decodes to INF; `compile` then threw `JsonException` (503) at `json_encode`. | `number` must be finite (422 `invalid_type`) | fixed | A5 |
| A8 | Meter | P2 | `daily_limit` and `ai_budget` (429) answered `Retry-After: 60` although the counter resets at 00:00 UTC. | `details.retry_after` = seconds to 00:00 UTC; the header follows | fixed | A6 |
| A9 | MySQL columns | P2 | `email_settings.templates` was `TEXT` (64 KB). Three templates of 4000 Arabic letters are about 75 KB after `json_encode` (6 bytes per letter) and are accepted by validation, so MySQL (strict) answered 503. SQLite never complained. Every other control column was checked against its validation (see "Column audit") and is wide enough. | `MEDIUMTEXT` in `control-mysql.sql`. A database already imported needs `ALTER TABLE email_settings MODIFY templates MEDIUMTEXT NOT NULL` | fixed | A7 (fails on MariaDB without the fix) |
| A10 | Gateway, caching | P2 | `If-None-Match` was compared with `===`. Apache's gzip handling and some proxies send `W/"..."` or lists, so apps never got a 304 behind them. | exact, weak and list forms match | fixed | smoke "If-None-Match weak/list" |
| A11 | Idempotency | P2 | `Idempotency-Key` was ignored on `ai` (a retry bought a second, billed completion) and on `objects` upload and delete (a retry stored a second R2 object and used quota twice). | Both routes use the same `once()` as documents and files; `docs/API.md` updated | fixed | smoke (route wiring); unit logic is `idempotency.php` |
| A12 | Accounts | P2 | Login was limited per IP only (12/min). One account could be guessed from many addresses. | extra budget `login-email`: 10 per minute per project and email (429 `too_many`) | fixed | smoke "wrong logins are throttled per account" |
| A13 | Mail | P2 | A mail refused by the daily cap (`limited`) kept its `request_id` for ever: the retry got 409 `request_conflict` although nothing was sent. | `limited`, and `failed` on Resend (Resend deduplicates by request id), may be retried with the same id; other unfinished attempts stay a conflict | fixed | A9 |
| A14 | AI | P2 | Any provider failure kept the reservation. A wrong key or model (provider 4xx, never billed) drained the budget until `ai_budget` 429. A 15 s timeout was short for long completions. | `ProviderHttp` adds `details.provider_status`; a 4xx other than 408 refunds the reservation; timeouts and 5xx keep it. AI timeout 25 s (R2 stays 15 s) | fixed | A10 (fails without the fix) |
| A15 | Owner inputs | P2 | Wrong-typed owner fields raised `TypeError`/`ErrorException` and answered 503: `view.section` not a string, `withdraw.id` or `rollback.revision` above the integer range. Found by the hostile-input fuzz (2760 owner requests). | validated as `invalid_input`, `not_found`, `unknown_revision` | fixed | A11 (fails without the fix) |
| A16 | Documents | P2 | `schema_version` sent as an array ("Array to string conversion") answered 503. Found by the app fuzz (587 requests). | non-scalar is `stale` 409 | fixed | A12 (fails without the fix) |
| A17 | Tests | P2 | `test/race.php` could not run on MySQL (its worker opened SQLite directly). | worker uses `Control::open` when MySQL is configured | fixed | race on both drivers |

## Accepted or left as is (with reason)

| ID | Area | Sev | Note |
|----|------|-----|------|
| L1 | Flags | P2 | An app sending a version that is not dotted digits (for example `1.0.0+5` or `2.0-beta`) gets 422 `invalid_version` for `config`/`flags`, so it cannot boot on it. Failing closed is the existing contract. Changing it to "ignore the version" would silently disable forced updates. |
| L2 | Flags | P2 | A rule with `max: "0"` is ignored (`!empty("0")`). Nobody ships version 0. |
| L3 | Accounts | P2 | Password length is counted in bytes (10 to 72): ten Arabic bytes are five letters. 72 is bcrypt's limit and also used with Argon2id. Emails must be ASCII (`FILTER_VALIDATE_EMAIL`); folding is ASCII lower-case, consistent with that. `profile` cannot clear a name (empty is 422). |
| L4 | Storage | P2 | An empty upload answers `too_large` 413 instead of a dedicated code. |
| L5 | Rate limits | P2 | Fixed one-minute windows allow up to twice the limit across a boundary. A bucket file holds at most 256 distinct clients per minute, then answers 429 for new ones (only reachable by flooding with spoofed sources). Registration is limited to 15 a minute per project, shared by everyone. |
| L6 | Requests | P2 | A chunked JSON body without `Content-Length` is read completely before the 413 (bounded by `post_max_size` 50M and `memory_limit` 128M). With a `Content-Length` it is refused before reading. |
| L7 | Idempotency | P2 | A replay is always HTTP 200 (a replayed `licenses/admin/issue` is 200 with `Idempotent-Replay: true`, the first answer was 201). |
| L8 | Mail | P2 | A SMTP failure with a request id stays `request_conflict` on retry (the message may have been delivered). The app must use a new id. |
| L9 | Storage | P2 | Failed R2 PUT leaves a `pending` row that counts against quota until deleted after 60 s (O3 in FINAL-REVIEW). |

## Reviewed, no defect found (evidence)

- Config and flags: ETag over the resolved body (revision, values, status); percent rollout is stable per installation (`hash(id/key/installation)`); rule order is first match; `2.0` equals `2.0.0` (F7); `version[]=` and `%00` answer 4xx (smoke); `installation[]=` answers 4xx.
- Notices: expiry uses `expires>now`, 30 per page by id; `withdraw` is by id inside the project; 500 per project.
- Documents: `limit` 1..20 with the `limit+1` probe so a page of exactly `limit` has `next:null`; `after` is an id cursor; 12288 bytes counted on the encoded body (13000 chars refused 413 in the smoke); `\u0000` is escaped, not stored raw; per-user filter on every query; server keys write as `server:<app>` and cannot read users' documents; edit and delete are compare-and-set on `revision` with the stored `current` in the 409; tombstones kept 30 days and the feed reports `reset` when the cursor is older.
- Storage: quota check and insert share one `BEGIN IMMEDIATE`; boundary `used+size<=quota` (exact); 1 MiB limit, content sniffing by `finfo` (HTML refused 415 in the smoke); names are metadata only (never a path), `Content-Disposition` is `filename*=UTF-8''` percent-encoded; downloads carry `nosniff` and `CSP: sandbox`; signed links are HMAC over id and expiry, 300 s, `hash_equals`.
- Mail: `strtr` is single pass (a recipient-controlled text cannot inject `{{code}}`); CR/LF in the subject refused; webhook replay table, 5 minute timestamp window, constant-time signature compare.
- Crash reports: folding by app, version, message and first four stack lines; 200 a day per app, 100 distinct kept.
- Events: 25 names per call, 40 distinct names a day with rollback of the refused call.
- AI and meter: reservation and counters in one writer lock; eight real processes against a cap of 5 admit exactly 5 (A13 in `audit.php`, both drivers).
- Owner session: password first, then TOTP; the accepted step is stored with `step<?` in a transaction (no replay inside the window); logout-all clears the table and the cookie; remember = 30 days with a 7 day idle limit.
- Gateway: every error is `{ok:false,code,message_key}` with the right status (404 unknown route, 415, 400, 413, 422, 429 with `Retry-After`, 503 with `Retry-After: 3`); no `X-Powered-By`; `Vary: Origin`; web apps answer CORS only for their registered origin, native apps and server keys refuse any `Origin`; preflight is answered before authentication and costs no quota.
- Hostile input: 587 app requests and 2760 owner requests with null, bool, float, negative, 2^70, 300-character, array, object, NUL, Arabic and path-like values in every field produced no 5xx after the fixes above.

## Column audit (control-mysql.sql against what the API accepts)

Every `INSERT` and `UPDATE` on a control table was traced to its validation. Widest accepted value against column:
`projects.name` 90/255, `description` 512/1024, `services` about 120/512; `apps.name` 80/255, `client` 180/190, `origin` 180/255, `scopes` 20 scopes about 450/2048; `keys.scopes` same;
`releases.reason` 180/255; `notices.title` 120/255, `body` 1500 chars (6000 bytes)/TEXT; `ai_routes.alias` 40/64, `model` 96/128; `connectors` sealed value about 1 KB/TEXT;
`email_settings.sender` 254/255, `templates` up to about 75 KB / now MEDIUMTEXT; `email_log` recipient and request are 64-hex HMACs, `message` 120/190; `email_events.event` 128/190;
`licenses.label` 80/255, `subject` 32/64, `features` 16 x 43 about 700/2048; `installations.name` 60/255; `trial_*` ids and digests are 64-hex; `crashes.message` 300 chars/TEXT, `version` 27/64, `fingerprint` 64/190;
`idempotency.scope` at most 139/190, `key` 8..64/64; `usage_daily.metric` at most 46/80; `audit.action` at most 42/64; `remote_files.name` 140/255.
Collation is `utf8mb4_bin` everywhere (case sensitive like SQLite; PAD SPACE only matters for values the API trims first). Integers come back as integers (`ATTR_STRINGIFY_FETCHES` off, `SUM()` normalised), and every SQL statement shape used on control tables (`INSERT OR IGNORE/REPLACE`, `ON CONFLICT`, `rowid` sub-selects, `GLOB`, `keys`/`key` quoting, `CAST`) is covered by `translate()` and exercised by the suites and the smoke on MariaDB. Time zone is forced to `+00:00` per connection.

## How it was verified

- `test/audit.php` (new, 14 sections) and every existing `test/*.php` on SQLite and on MariaDB 13.0.2 (`all PASS`, listed in the report to the owner). Each new section was shown to fail with its fix stashed.
- `tools/gateway-smoke sqlite|mysql <socket> <db> <user> <password>`: builds its own tree and random owner credentials under a temp directory, starts `php -S` on a free local port and drives the real `Gateway.php`: owner login (password + TOTP, `__Host-` cookie), project, apps (native and web), keys, config with ETag variants, CORS and preflight, error envelope, content type and size limits, accounts (register, case folding, parallel refresh, per-account throttle), documents (create, replay, mismatch, size, pagination), multipart upload replay, signed link, events, crash, notices, mail and AI refusals, trials, license admin (201, replay, key required, public key refused), per-IP 429 with `Retry-After`, and the two fuzz passes. It deletes its temp tree and never reads `private/` or `release/`.

## Could not verify

- MySQL 8: only MariaDB 13.0.2 was available. `CAST(... AS SIGNED)` and `MEDIUMTEXT` are standard, but the 8.0.x parser was not run. Expression defaults (`DEFAULT ('[]')`) need MySQL 8.0.13 or newer, as `control-mysql.sql` already states.
- Deadlock and lock-wait: the 1205/1213 to 503 mapping was read, not provoked. The writer lock giving up after 5 s (503 `busy`) is tested (A14).
- Apache, nginx and Plesk behaviour (`.htaccess`, `mod_remoteip`, `expose_php`, the trailing-slash rewrite) and a real R2, Resend, SMTP, OpenAI or Gemini round trip.
- Python suites (`test/*.py`) and the Dart SDK were not re-run: they need the owner's disposable server on 8789.
