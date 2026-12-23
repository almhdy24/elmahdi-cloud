# API reference (current behaviour)

Base: `https://api.almhdy24.com`. Production is live and used by Waraqatak 1.6.2: changes to routes, fields and error codes are additive only. Times are UTC epoch seconds; Khartoum (UTC+2, no DST) is a display concern for clients.

## Envelope

Success: `{"ok":true, ...}`. Failure: `{"ok":false,"code":"<code>","message_key":"<code>","details":{...}}` (`details` only when the server has safe context, for example a stale edit returns the stored `revision` and `current` data). HTTP status follows the code. 429, 503 carry `Retry-After`. The console maps every code to Arabic in `panel.almhdy24.com/src/messages.ts`. No stack traces, SQL or paths are returned; unexpected errors become `unavailable` 503.

## Health

`GET /api/v1/health` is a cheap liveness answer (`status: online`) and touches nothing. `GET /api/v1/health/ready` (B5) opens the console database and checks that the data folder is writable: `200 {"ok":true,"status":"ready"}` or `503 {"ok":false,"status":"unavailable"}`, never with details; the answer is cached for 3 seconds. Point an uptime monitor at `/health/ready`.

## Event insights in the owner report

`view` with `section=analytics` and a `report` adds `insights` (D5 to D8) once the tables exist (MySQL: `migrations/2026-12-23-event-insights.mysql.sql`): `active[]` `{day, active, new}` (exact daily active and new installations), `uniques[]` `{name, uniques}` (distinct installations per event over the range, HyperLogLog, about 3 % error), for the chosen `event` `props[]` `{prop, value, count}` and `versions[]` `{version, count}`, `retention[]` `{day, size, d1, d7}` (cohorts by first day; `null` until measurable), and `funnel[]` `{name, count}` for `report.funnel`, an ordered list of up to 5 event names (installations whose first time of each step is on or after the previous one). Limits a day: 10 properties per event, 50 values per property and 20 versions per event; more are counted as `(other)`. Daily rows are kept 90 days.

## App routes

All under `/api/v1/projects/{project}/envs/{env}/apps/{app}`, key in `X-Project-Key`, user token in `Authorization: Bearer`.

| Route | Methods | Scope | Notes |
|---|---|---|---|
| `config`, `flags`, `notices` | GET | `config.read`, `flags.read`, `notices.read` | ETag and `If-None-Match` (exact, weak `W/` or a list) for config and flags |
| `database/{collection}` | GET, POST | `documents.read` / `documents.write` | ops `create edit delete list get changes`; `changes` (scope `documents.read`) takes `after` (sequence, 0 first) and `limit` (1 to 100) and returns `changes` (latest state per document: `{seq,id,deleted,revision,data}` or a tombstone `{seq,id,deleted:true}`), `cursor`, `more` and `reset` (start again from 0; since A4 only a cursor from before the store's one-time feed migration can get it: the newest row of every document, tombstones included, is kept, and only superseded rows older than 30 days are pruned, so `after=0` always returns every live document); a person only sees their own documents; page size 1 to 20; document at most 12288 bytes; edit and delete need `revision`; `stale` 409 returns `details.revision` and `details.current` |
| `auth/{op}` | POST | `auth.start` | ops: `register login refresh logout logout-all me profile sessions revoke request-verification verify request-reset reset delete-account`; 30 requests per minute per IP (`refresh` separately: 120 per minute per IP), and `login` also 10 per minute per account (`too_many` 429) |
| `licenses/redeem`, `licenses/check` | POST | `licenses.use` | public key only. `check` also counts an active free trial (grant `mode: "trial"`) |
| `licenses/trial/start`, `licenses/trial/status` | POST | `licenses.use` | public key only; free trial, see below |
| `licenses/admin/{action}` | POST | `licenses.manage` | **server key only**; license administration, see below |
| `app-storage`, `storage`, `objects` | POST | `files.*`, `objects.*` | local files at most 1 MiB, types jpeg, png, webp, pdf, plain text |
| `files/{id}` | GET | none, signed or public | signed links last 5 minutes |
| `events` | POST | `events.write` | up to 25 events per call, 40 distinct names per day. Each item is a name (as before) or `{name, props}` with at most 5 flat properties (keys `[a-z][a-z0-9_]{0,23}`, values string up to 64 characters, number or boolean); optional body `version` (`1.6.2+38` accepted). With `X-Installation-Key` the console gets daily actives, unique installations, retention and funnels (D5 to D8; the key is stored only as an HMAC). Answer unchanged: `accepted` (and `dropped`) |
| `mail` | POST | `mail.send` | server keys only |
| `crash` | POST | `crash.write` | body `message` (300), `stack` (4000, optional), `version` (dotted number; a Flutter `1.6.2+38` is accepted and stored as `1.6.2`) only; identical crashes (same app, version, message, top four stack lines) fold into one row with a counter; 200 reports per app per day (`too_many` with `retry_after`), 100 distinct crashes kept per app; shown in console Analytics. Apps must not send personal data |
| `ai` | POST | `ai.use` | 10 per minute per IP, per-app daily request and budget caps |
| `feedback/{send,attach,mine}` | POST (`mine` also GET) | `feedback.write` | public key only, `X-Installation-Key` required, optional `Authorization` links the account; bug reports and ideas with up to 3 attachments. See `docs/FEEDBACK.md` |
| `backup/{put,list,get,delete}` | POST (`list`, `get` also GET) | `backup.use` | public key plus `Authorization: Bearer` (auth service); per-account opaque backups, versions, quotas. See `docs/APP-BACKUP.md` |
| `push/{register,unregister,topics,preferences}` | POST | `push.register` | public key only, `X-Installation-Key` required, optional `Authorization` links the account; FCM tokens, topics and opt-out. See `docs/PUSH.md` |
| `sync/{status,hello,push,pull,ack}`, `sync/group/create`, `sync/devices/{add,revoke,list}`, `sync/snapshot/{put,get}`, `sync/keys/{put,get}`, `sync/pair/{post,get}` | POST | `sync.use` | public key only; device-signed (`X-Sync-*`) except `pair/*`; Waraqatak sync relay, see `docs/SYNC_RELAY.md` |

License check and trial status, config and flags share separate caller and app minute buckets at the same limits as ordinary traffic. Redemption and trial start keep their existing daily accounting and use the ordinary minute buckets. The app minute check precedes daily reservation, including for sync.

Per-minute limits per caller (B6): a request with a valid `X-Installation-Key` is limited to 120 a minute for that installation, with a guard of 1,200 a minute per address (many phones can share one carrier address); without an installation key, 120 a minute per address. `429 too_many` with `retry_after`.

Daily request allowance (the app's `daily`, 1 to 1,000,000, or 0 for no daily cap with the per-minute budget at its 20,000 maximum, reset 00:00 UTC; each app also has a per-minute budget of 10 times its average rate, at least 1,200 and at most 20,000, `429 too_many`; `429 daily_limit` with `retry_after`): every service counts on `requests`, except that `licenses/*` (not `licenses/admin/*`), `config` and `flags` are checked against their own `requests.core` counter (same size, also shown in `requests`), while ordinary traffic cannot consume the core daily allowance, and `sync/*` never counts there at all (its own `sync` and `sync.pair` counters, see docs/SYNC_RELAY.md). Every `429` an app answers is counted as `refused.<code>` (for example `refused.daily_limit`, `refused.too_many`) in `usage_daily`; the console Overview reads these.

JSON bodies must be `application/json`, depth 32, at most this many bytes (`Gateway::BODY_LIMITS`, `413 too_large` when exceeded, checked against `Content-Length` before the body is read):

| Route | JSON body limit |
|---|---|
| `auth/*` | 8 KiB |
| `licenses/*` | 4 KiB |
| `events` | 16 KiB |
| `ai` | 40000 bytes (prompt at most 8000 characters) |
| `push/*`, `feedback/*` | 16 KiB |
| `backup/*` | 7 MiB (a 5 MiB blob as base64) |
| `sync/push`, `sync/snapshot/put` | 9 MiB (6 MiB of envelopes as base64) |
| `sync/pair/post` / other `sync/*` | 16 KiB / 64 KiB |
| `database/*`, `storage`, `objects`, `app-storage`, `mail` | 96 KiB (a document is further limited to 12288 bytes) |
| `owner/*` | 96 KiB |

Multipart uploads: the request at most 1.06 MiB (`Content-Length`), the file at most 1 MiB. `feedback/send` and `feedback/attach` take multipart bodies up to 3.06 MiB (3 files of at most 1 MiB), `backup/put` up to 5.1 MiB (one file, at most 5 MiB). Resend webhook: 64 KiB. Each app has a daily request cap (`daily_limit` 429). A 429 `too_many` comes from the limits stored on disk (`rate-XX` files in the data folder, so they survive restarts and are shared by all PHP workers): per IP per route group, plus 240 requests per minute per signed-in person per app, 1200 per minute per server key or app. `Retry-After` is the seconds left in the window (also `details.retry_after`). `daily_limit` and `ai_budget` carry the seconds until 00:00 UTC.

### Idempotency

Send `Idempotency-Key: <8 to 64 characters of A-Z a-z 0-9 _ ->` on `database` create, edit and delete, on `push/*`, on `feedback/send` and `feedback/attach`, on `backup/put` and `backup/delete`, on `storage` and `objects` upload, update and delete, on `ai`, and on `licenses/redeem`. The same key and payload (for uploads, the same file) returns the stored result with `Idempotent-Replay: true`; the same key with another payload or route is `409 idempotency_mismatch`; a request still running with that key is `409 in_progress`. Failed requests store nothing, so a retry runs again. Keys are scoped to project, app and person, expire after 24 hours and are pruned on use. Results are kept in the control database (outside app snapshots). Owner `push-send` (real sends) and `push-purge` **require** the key (`400 idempotency_required`); a replay returns the stored answer. Not keyed on purpose: `register` (the email is unique, and storing a reply that holds tokens is not worth it; the SDK signs in on `email_taken`), `delete-account` (repeatable), `refresh` (rotation), and the other owner actions (each carries the project `version`, so a duplicate is `409 stale`).

### Accounts

- Passwords: Argon2id when PHP has it, otherwise bcrypt cost 12; rehashed on login when needed. Minimum 10 characters.
- `refresh` rotates the token. An already used refresh token presented again: within 30 seconds it is a lost reply or a parallel refresh and gets one more token pair; later, if the pair it was exchanged for was never refreshed (the reply was lost), that unused pair is replaced by a new one with the same device name, so a weak network never signs the person out (B3); only when that replacement was itself refreshed (both old and new used: the token was copied) are all sessions of the account revoked (`refresh_reuse` 401).
- `delete-account` needs the password. It deletes the account, tokens, documents and local files of that person. The person's R2 objects are deleted too; any that R2 refuses stay in `remote_cleanup` and are retried lazily (up to once a day each) until R2 accepts, never dropped.

## Free trial (app side)

`POST .../licenses/trial/start` and `.../licenses/trial/status`, body `{}`. Headers: `X-Project-Key` (public), `X-Installation-Key` (64 hex, required for start), optional `X-Hardware-Fingerprint` (64 hex) and `Authorization: Bearer` (account). Only server time is used; the client sends none.

Response: `{state, started, expires, features, remaining_seconds, days, server_time}` plus `created` on start. `state` is `eligible` (can start), `active`, `expired` (at the expiry second), `converted` (a redeemed or admin-issued license is active; start creates nothing) or `disabled` (the owner has not enabled trials for this app). A trial is claimed by installation key, hardware fingerprint and account: any known identity returns the same trial and links the new ones, so reinstalling or clearing data does not restart it. Starting is idempotent. Settings per app (owner actions `trial-settings`: `app enabled days(1-90) features`, `trial-reset`: `trial` or `subject`; both need the password). Disabling stops new trials; running ones finish. Limits: 6 starts per minute per IP, 60 per minute per app, 300 new trials per app per day (`daily_limit`).

Errors: `trial_disabled` 403, `installation_required` 422, `fingerprint_required` 422, `daily_limit` 429, `too_many` 429.

## License admin API (server to server)

`POST .../licenses/admin/{action}` with a **server key** that holds `licenses.manage` (never allowed on public keys; `issue` of a public key with it is `invalid_scope`). JSON body. Mutations (`issue invite extend revoke release cancel trial-reset`) require `Idempotency-Key` (`400 idempotency_required`); replay returns the stored answer with `Idempotent-Replay: true`, another body is `409 idempotency_mismatch`. Each mutation writes an audit row `license-api:<action>:<key id>`. Limits: reads 120/min per IP and 240/min per key; mutations 30/min per IP and 60/min per key.

| Action | Body | Result |
|---|---|---|
| `list` | `status` (active pending expired revoked), `mode`, `search` (label, id or user id), `limit` 1-100 (25), `offset` | `licenses`, `more`, `limit`, `offset`, `next_offset` |
| `get` | `id` | `license` (with `devices`), `events` (last 25) |
| `issue` | `label mode features seats days hardware fingerprint subject` as in the console (`days` 0 is permanent) | `license`, and `code`, `code_until` unless bound to a user. HTTP 201 |
| `invite` | `id` | new `code` (valid 24 hours), replaces the old one |
| `extend` | `id days` | `license`; starts from now if expired; `permanent` 409 on permanent |
| `revoke`, `cancel` | `id` | `license`; revoke is final |
| `release` | `id seat` | frees one device seat |
| `events` | `id limit before` | `events` newest first, `more`, `next_before` |
| `users-search` | `search` (2+ chars), `limit` 1-25 | `users` (id, email, name, active, verified) |
| `trials` | `status` (active expired reset), `limit`, `offset` | `trials`, paging as `list` |
| `trial-reset` | `trial` or `subject` | `reset` count |

Responses never contain code hashes, pins, credentials or fingerprints; the only secret is the one-time `code` (an idempotent replay returns the same code for 24 hours). Account licenses bound to a user need no code. Suspended or unknown users are `invalid_user`; unverified users are accepted.

New error codes: `unknown_license` 404, `unknown_trial` 404, `trial_disabled` 403, `invalid_trial` 422, `idempotency_required` 400, `invalid_limit` 422 (paging), `invalid_input` 422 (filters). Existing ones keep their meaning: `inactive_license`, `permanent`, `seat_limit`, `stale` (unknown seat), `claimed` 409; `invalid_invite`, `hardware_mismatch` 403; `denied`, `disabled` 403 (wrong scope or key kind, paused environment, service off); `unknown_app` 404 (suspended app).

## Owner routes

`POST /api/v1/owner/{action}` with header `X-Cloud-Console: 1`, the panel origin and the session cookie. Every action except `login` needs a session. Password re-entry is required for: `issue rotate restore license license-policy trial-settings trial-reset application ai-route connector email-settings push-purge trash trash-purge` and for `file` with `op=delete`, and for `feedback-delete`, `backup-purge-user`, `app-archive`, `app-restore`, `app-delete`, `app-purge`, `backup-download`, and for `push-send` when it starts a new message to anything other than one installation (`audience.type` other than `installation`; a dry run, `continue` and `cancel` do not need it). `backup-download` answers with the file (`application/octet-stream`, `X-Backup-SHA256`) instead of JSON; the body is `{project, env, digest, password}` plus an optional `target` (an app slug: that app's private store is searched; without it the shared store) where `digest` is the SHA-256 of one kept backup. `client-info` (session only, no body) answers how the server sees the caller: `detected_ip`, `remote_addr`, `proxy_headers_present` (names), `trusted_proxies`, `rate_limit`, `verdict`, `advice`. Deleting keys: `key-delete` `{key_id, password, version}` removes a **revoked** key with its app binding and label (`key_active` 409 for an active key: revoke it first; `unknown_key` 404); audited as `key-delete:<key id>`. Restoring an archived app does not bring back a deleted key. API keys (D10): `issue` takes an optional `label` (at most 40 characters, owner-only, never sent to apps); `rotate` carries the label to the new key; `key-label` `{key_id, label}` (session only, `version` as usual) sets or clears it; `view` `section=keys` adds `label` and `last_used` (epoch seconds, written at most once an hour per key, `null` if never used) to every key and `key_labels` (false on MySQL until `migrations/2026-12-23-key-meta.mysql.sql` is imported; saving a label then answers `409 schema_outdated`). Owner events (`owner-login`, `owner-login-failed`, `owner-logout`, `owner-logout-all`, `owner-disconnect-session`) are audited with no project and shown in Activity for 90 days.

| Action | Password | Audit | Notes |
|---|---|---|---|
| `login` | yes (and TOTP) | `owner-login`, `owner-login-failed` | no project |
| `logout`, `logout-all`, `disconnect-session` | no | `owner-*` | session only |
| `sessions`, `view`, `health`, `disk`, `push-list`, `push-devices`, `push-test` | no | no | read only (`push-test` asks FCM to validate a message, delivers nothing) |
| `create`, `settings`, `draft`, `publish`, `rollback`, `collection`, `document`, `user`, `notify`, `withdraw`, `disk-settings`, `revoke`, `backup` | no | project audit (`audit` table) | reversible or protective; `backup` copies only |
| `issue`, `rotate`, `application`, `ai-route`, `connector`, `email-settings`, `license`, `license-policy`, `trial-settings`, `trial-reset`, `restore`, `push-purge` | yes | project audit | secrets, money or data replacement |
| `push-send` | no | `push-send`, `push-continue`, `push-cancel` | sends in chunks, one call per Continue; needs `Idempotency-Key`; `dry_run` is a read. Details, limits and the audience types are in `docs/PUSH.md` |
| `file` | only for `op=delete` | project audit | deleting is permanent |
| `feedback-list`, `feedback-get`, `feedback-export`, `backup-stats` | no | no | read only (`feedback-get` marks the ticket read). `project` and `env` only; no `version` |
| `feedback-update`, `feedback-reply` | no | `feedback-update`, `feedback-reply` (no text, no ids) | no `version`, no bump; `feedback-reply` takes an optional `Idempotency-Key` |
| `feedback-delete` | yes | `feedback-delete` | hard delete of one ticket and its files |
| `backup-settings` | no | `backup-settings` | carries and bumps the project `version` |
| `backup-purge-user` | yes | `backup-purge-user` | removes one account's backups of one app; optional `Idempotency-Key` |
| `trash` | yes | project audit `trash` | soft delete (see below) |
| `trash-list`, `trash-restore` | no | `trash-restore` | restore is reversible |
| `trash-purge` | yes | owner-level `trash-purge:project/env`, `trash-auto-purge:project/env` (no project: the project is gone) | permanent; takes the exclusive gate lock like `restore` |

All project actions except `create` carry the project `version`; a stale one is `409 stale`.

Backups: the last three are kept per store (`<id>.backup`, `.2.backup`, `.3.backup`; an app with private data uses `<id>_<app>.*`). `backup` without `target` backs up the shared store **and** every app store with private data; with `target` only that app's store. The reply keeps `digest`, `kept`, `dropped` (of the first store) and adds `stores[]`: `{app (null for shared), name, digest, kept, dropped, users, documents, files, bytes}`. Provider tests: `provider-test` `{service, password, to?, model?}` runs one real round trip with a configured provider of the environment: `resend` sends one test email to `to`; `r2` writes, reads back and deletes `ec/_provider-test/<random>.txt`; `openai` / `gemini` ask one short prompt with `model` (or the model of the first AI route of that provider; `model_required` 422 otherwise). Answer `{service, ok, ms, ...}` (`message_id`, `bytes`/`read_back`/`deleted`, or `model`/`reply`/tokens). Errors: `connector_disabled` 503, `invalid_email` 422, `provider_unavailable` / `provider_response` 502. Password-gated and audited as `provider-test:<service>:<ok|failed>`; Firebase keeps `push-test`. Owner alerts (review feature 2): `alert-settings` `{email}` (session only; empty turns alerts off; `invalid_email` 422) stores the address, and `view` `section=settings` returns `alerts: {email}`. The owner then gets an email when an app first hits `daily_limit` in a UTC day, and when its `too_many` refusals reach 500 in a day; at most once per app, reason and day, through the project's Resend provider or SMTP from `.env`. MySQL needs `migrations/2026-12-23-owner-alerts.mysql.sql`. Audit log: rows of key, app, collection, user, backup and restore actions name their item (`revoke:<key id>`, `collection:notes`); `view` `section=recovery` takes `audit_q` (text in the action or item, up to 40 characters) and `audit_before` (an audit `id`), returns `logs[]` with `id` (40 per page, newest first) and `logs_more`. On `auth`, `database` and `storage` without `target`, `view` adds `private_stores[]` (`{app, name, users, documents, files}`): the apps whose own store holds that kind of data (B2). `view` adds `backup_stores[]` on `overview` (`{app, name, has_data, backup}`) and `backup_sets[]` on `recovery` (`{app, name, live:{users,documents,files,bytes}, backups:[{created, digest, users, documents, files, bytes}]}`). Creating a fourth drops the oldest and the reply says `dropped:true`. Restore accepts the digest of any kept backup, needs a paused environment and the password, and first saves the live data as `<id>.prerestore.backup` (one slot).

## Hosting files

`public/.user.ini` sets `display_errors=0` and `log_errors=1` and is denied by `public/.htaccess`, as are `.env*`, `*.sqlite*`, `*.backup`, `*.log`, `*.sql`. Headers: `X-Robots-Tag: noindex`, `nosniff`, HSTS, and `Cache-Control: no-store` on API responses.

## Push notifications

Firebase Cloud Messaging, built on the vault (`connector` service `fcm`: the service-account JSON, sealed, never shown again). Setup, limits, flows and the stale-token behaviour are in `docs/PUSH.md`. Summary of the contract additions:

- Scope `push.register` (public keys only; a server key with it is `invalid_scope`). Routes `push/register`, `push/unregister`, `push/topics`, `push/preferences` with `X-Installation-Key`.
- Owner actions `push-send`, `push-list`, `push-devices`, `push-purge`, `push-test`. A send returns `{message, more, processed}`; while `more` is true the console calls `push-send` again with `{message, continue: true}`.
- New error codes: `invalid_token` 422, `invalid_platform` 422, `invalid_locale` 422, `invalid_topic` 422, `topic_limit` 422, `not_registered` 404, `device_limit` 409, `invalid_audience` 422, `invalid_push` 422, `invalid_push_data` 422, `invalid_push_link` 422, `empty_audience` 422, `audience_too_large` 422, `push_not_found` 404, `push_finished` 409, `fcm_auth`, `fcm_denied`, `fcm_rejected`, `fcm_unreachable` (502). Existing codes keep their meaning (`daily_limit` 429 with `retry_after`, `in_progress` 409, `connector_disabled` 503, `idempotency_required` 400, `stale` 409).
- Provider hosts allowed in `ProviderHttp`: `oauth2.googleapis.com`, `fcm.googleapis.com`.

## Feedback inbox and App data backups

Details, limits and examples: `docs/FEEDBACK.md`, `docs/APP-BACKUP.md`.

- Scopes `feedback.write` and `backup.use` (public keys only; a server key holding either is `invalid_scope`). App routes `feedback/{send,attach,mine}` (need `X-Installation-Key`) and `backup/{put,list,get,delete}` (need the account token). Owner actions `feedback-list`, `feedback-get`, `feedback-update`, `feedback-reply`, `feedback-delete`, `feedback-export`, `backup-settings`, `backup-stats`, `backup-purge-user`. Signed attachment links: `GET /api/v1/projects/{project}/envs/{env}/feedback-files/{file}/{app}?expires=&sig=` (5 minutes, HMAC bound to environment, app, file and expiry; `404 not_found` otherwise).
- Headers: `X-Installation-Key` (feedback), `Authorization: Bearer` (backup, optional on feedback), `Idempotency-Key`. No new CORS header is needed.
- New error codes: feedback: `invalid_feedback` 422, `message_too_long` 422, `invalid_contact` 422, `invalid_extra` 422, `invalid_attachment` 422, `attachment_limit` 409, `feedback_limit` 429, `feedback_not_found` 404, `invalid_labels` 422, `invalid_note` 422, `invalid_reply` 422. Backups: `invalid_backup` 422, `backup_checksum` 422, `backup_too_large` 413, `version_conflict` 409 (`details.current_version`), `backup_user_quota` 409, `backup_app_quota` 409, `backup_names` 409, `backup_not_found` 404, `backup_disabled` 403, `backup_corrupt` 500, `invalid_backup_settings` 422 (a missing account token is `401 unauthorized`). Both: `schema_outdated` 409 when the MySQL tables were not imported. Existing codes keep their meaning (`quota` 409, `too_large` 413, `unsupported_type` 415, `invalid_limit` 422, `stale` 409, `too_many` 429).
- Schema: five new console tables (`feedback_tickets`, `feedback_replies`, `feedback_files`, `app_backup_settings`, `app_backups`), created on first use on SQLite and added to `control-mysql.sql` for MySQL. Bytes of attachments and backups are rows of the app's data store `files` table (subjects `fb:<ticket>`, `bk:<account>`), so quotas and Usage include them.

## Sync relay

Contract `waraqatak-sync` v1.0.0-rc.2. Details, limits, switches, runbook and deploy steps: `docs/SYNC_RELAY.md`; how the 22
rc.1 readings were resolved: `docs/SYNC_RELAY_NOTES.md`.

- Sync space (rc.2): an app's groups live in its own space, or in its host's when the owner links it (`sync-link`). The space is
  resolved from the app in the path; a request never names it. A device answers only through the app it was registered or
  first seen through (otherwise `unknown_device` 403).
- Licence freshness (rc.2): `devices/list`, `push`, `pull`, `ack`, `snapshot/put`, `snapshot/get` answer `hello_required` 428
  when the device's last licence confirmation (group/create, devices/add, hello) is 24 hours old or older. `status`,
  `devices/revoke`, `keys/*` and `pair/*` are never gated.
- `hello` also answers `snapshot_wanted` (bool). `devices/revoke` accepts `batches[]` (at most 4, admin unlinking another device)
  and then answers `accepted`, `duplicates`, `rejected[]`. `snapshot/put` answers `complete`, `received`, `missing[]`, `kept`.
  `keys/put` `{device, box}` (admin, box at most 8 KiB), `keys/get` `{}` → `box` or null (own slot only).

- Scope `sync.use` (public keys only; a server key holding it is `invalid_scope`). Turning it on for an app never changes keys already issued.
- Headers: `X-Installation-Key` (licence), `X-Sync-Group`, `X-Sync-Device`, `X-Sync-Timestamp`, `X-Sync-Nonce`, `X-Sync-Signature` (allowed in CORS), `Idempotency-Key` on push.
- Error codes: `sync_disabled` 503, `relay_disabled` 503, `protocol_mismatch` 422, `schema_mismatch` 422, `group_mismatch` 422, `invalid_group` 422, `clock_skew` 401, `bad_signature` 401, `replayed_request` 401, `unknown_device` 403, `device_revoked` 403 (409 on add), `not_admin` 403, `licence_required` 402, `group_exists` 409, `device_cap` 409, `group_quota` (per batch, 409 for snapshots), `cursor_expired` 410, `invalid_cursor` 422, `bad_envelope` 422, `invalid_pairing` 422, `pairing_slot_used` 409, `too_large` 413, `hello_required` 428, `rate_limited` 429. Per batch in `rejected[]`: `bad_envelope`, `too_large`, `group_mismatch`, `unknown_device`, `device_revoked`, `bad_signature`, `equivocation`, `group_quota`.
- Owner actions: `sync-stats` (no version; answers `link` `{host, guests[], own_devices}` and shows the space's groups), `sync-settings`
  (`sync_linked` 409 on a linked app), `sync-switches` (version; publishes the three Remote Config keys at once), `sync-group-delete`
  (version and owner password), `sync-link` `{app, host|null, revoke_devices?}` (version and owner password; `invalid_sync_link` 422 for
  a self link or a chain, `unknown_app` 404, `sync_link_in_use` 409 while the app has its own groups, or, when unlinking, while
  devices of the app are active in the host's groups unless `revoke_devices` is true; details `devices`). Audit rows with the same names.
- Storage: `writable/cloud/sync.sqlite`, created on first use; migration 2 (rc.2) adds `sync_links`, `sync_keys` and three
  columns, on the first sync request after deploy. No change to the console database.

## Trash (environments and projects)

Owner actions, see `docs/TRASH.md` for the full behaviour.

- `trash` `{project, env?, confirm, version?, password}`: with `env`, soft-deletes one environment (`confirm` is `project/env`, `version` must match, else `409 stale`); without `env`, every live environment of the project (`confirm` is `project`). Reply `{trashed:["project/env",...], purge_after}`. The environment answers apps and owner actions with **`410 project_trashed`** at once (keys, auth, push, licenses, trials, webhooks, downloads), nothing is deleted, and the `enabled` flag is untouched.
- `trash-list` `{}`: `{items:[{project,env,name,trashed_at,purge_after,days_left,purging,erasable_at,bytes,remote_files}], schema_outdated, retention_days}`. `schema_outdated:true` means the MySQL ALTER in `docs/DEPLOY-PLESK.md` is not applied (the list is empty then).
- `trash-restore` `{project, env}`: back to the state it had (paused stays paused). `409 not_trashed`, or `409 purging` once a permanent delete started.
- `trash-purge` `{project, env, confirm: "project/env", password, abandon_remote?}`: only for an item already in Trash for at least 60 s (`409 too_soon`). Deletes R2 objects first through the `remote_cleanup` queue, then the SQLite files, then every console row of the environment in one transaction. Reply `{purged:true}`, or `{purged:false, remote_remaining:n}` when R2 did not answer in time: call it again (nothing else is removed and the item can no longer be restored). `abandon_remote:true` skips the objects that cannot be deleted (explicit, audited as `trash-purge-abandoned`). Repeating it after success answers `{purged:true, already:true}` (it is idempotent by itself; `Idempotency-Key` is not used on it because a stored `purged:false` must never be replayed). `trash` and `trash-restore` accept an optional `Idempotency-Key`.
- Items older than 30 days are erased automatically on the next owner request (at most two per request, 12 s budget, only when no app request is running).
- Name reuse: creating `project/env` while it is in Trash is `409 trashed`; after the purge the name is free and gets a new id. Items in Trash still count toward the 12 environments.
- New error codes: `project_trashed` 410, `trashed` 409, `already_trashed` 409, `not_trashed` 409, `too_soon` 409, `purging` 409, `wrong_confirmation` 422, `schema_outdated` 409, `purge_failed` 503.
- Not an existing contract change: every other owner action on a trashed environment now answers `410 project_trashed` instead of working; `view`'s `projects` list and the default environment skip trashed ones.

## App config files

Built by the console in the browser while a public key is on screen; no server route. Format and rules: `docs/CLOUD-CONFIG.md`.

### Owner operations

Owner `health` and `view` with `section=overview` include `operations`. Public health responses are unchanged.

- `operations.counters` holds best-effort local totals since the counter file was created. `console_failures` counts failed console opens, `lock_waits` counts contended MySQL named locks, `lock_timeouts` counts named lock timeouts and MySQL lock wait timeouts, and `sqlite_busy` counts SQLite busy or locked errors reaching the gateway.
- `operations.jobs.sync_purge` and `operations.jobs.offsite_backup` each report `last_run` and `last_success` (Unix seconds or null), `failed` (latest completed attempt), `stale` (no success within 26 hours), and `result` (counts or an empty array). Only CLI runs update these records. Offsite counts are `files`, encrypted `bytes` and `removed`. Purge counts are `visited` groups and removed `entries`, `pairs`, `nonces`, `uploads`, `groups`, `usage`, `links` and `counters`.
- Daily usage adds `svc.<service>` (requested route, including `files` and `feedback-files`) and `status.<class>` (such as `status.2xx`, `status.3xx`, `status.4xx`, `status.5xx`). Each response after app lookup contributes once to each dimension, including refusals. Recording is best effort during outages. These metrics do not spend quota.
