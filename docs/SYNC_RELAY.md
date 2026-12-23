# Sync relay (Waraqatak device sync)

Branch `feat/sync-relay`, built on `feat/storage-budget`. Implements the relay side of the Waraqatak sync contract, private repo
`almhdy24/waraqatak-sync` tag `v1.0.0-rc.2`, section 8 plus the relay parts of 6.5, 6.7, 6.7.1, 11 and 13. How the 22 rc.1
readings were settled: `docs/SYNC_RELAY_NOTES.md`. Nothing of this branch is deployed; note that Waraqatak 1.6.2 already uses
the production Cloud (licences, config), so check the live files with `tools/live-diff` before any deploy.

## Sync link: Android and Windows in one group

The Android build uses the Cloud app `waraqatak`, the Windows build `waraqatak-windows` (both project `waraqatak`, environment
`prod`; verified in both apps' `lib/core/constants/cloud_config.dart`). Groups are kept per **sync space**: by default an app's
own; the owner links `waraqatak-windows` to the host `waraqatak` (Console, Sync, app Waraqatak Windows, **Sync link**, Link to
another app, password). Then:

* The relay resolves the space from the app in the request path; a client never sends it. Groups, pairing slots, key slots,
  retention and quotas are the host's.
* Each app keeps its own route, key, `sync.use` scope, metering, budget and licence. Each device records its origin app (the
  founder at create, an added device at its first signed request) and is answered `unknown_device` through any other app.
* Switches: the device's own app **or** the host can stop it; an archived, disabled or deleted host stops the linked app.
* Rules: same environment only, no self link, no chains, refused while the linking app has groups of its own
  (`sync_link_in_use`). Removing the link while that app's devices are active needs "Also unlink its devices" (they become
  tombstones). Deleting the guest app tombstones its devices and drops the link; deleting the host deletes its groups and links.

## What it is

A mailbox per sync group. Devices of one business push sealed, signed batch envelopes; the relay checks each author's Ed25519
signature against the key registered for the group, stores the bytes, and hands them out by cursor or by vector. It never
decrypts and never inspects a payload: it reads only the clear envelope header (group, device, replica, sequence, epoch, key id,
type) and sizes. One newest snapshot per group. Unsigned, short-lived pairing slots for linking a new device.

## Routes

All `POST`, JSON, under the app base `/api/v1/projects/{project}/envs/{env}/apps/{app}/`. Answers `{"ok":true,...}` or
`{"ok":false,"code":...,"message_key":...}` (the gateway envelope; `details` only for safe context such as `retry_after`).

| Route | Signed | Body | Result |
|---|---|---|---|
| `sync/status` | yes | `{}` | `server_time_ms`, `flags`, `limits` (answers even when switched off) |
| `sync/group/create` | by the key in the body | `group`, `sign_pub`, `platform` | licence checked; `group_exists` 409 |
| `sync/devices/add` | admin | `sign_pub`, `platform`, `admin` | licence checked; `device_cap` 409, re-adding an admitted device is a no-op, a revoked one `device_revoked` 409 |
| `sync/devices/revoke` | admin or self | `device`, optional `batches` (≤ 4, admin unlinking another device) | `unknown_device` 404; with batches: `accepted`, `duplicates`, `rejected[]`; never needs a fresh licence |
| `sync/devices/list` | yes | `{}` | `devices[]`: `id platform admin revoked last_seen_ms` |
| `sync/hello` | yes | `LocalHello` | `hello` (`PeerHello`: protocol, min_protocol, schema, group, time_ms, flags, vector, peer_id `relay`), `server_time_ms`, `snapshot_wanted`; licence checked and stamped |
| `sync/push` | yes | `batches[]` (base64url envelopes, at most 50 and 6 MiB) | `accepted`, `duplicates`, `rejected[]` (codes in input order); `Idempotency-Key` honoured |
| `sync/pull` | yes | `cursor` + `limit` (1..200), or `have` + `limit` | `batches[]`, `next_cursor`, `more`; `410 cursor_expired` below the floor |
| `sync/ack` | yes | `cursor` | moves the device's ack cursor forward only, never past the head |
| `sync/snapshot/put` | yes | `snapshot`, `cursor` (one part) or also `part`, `parts`, `sha256` | `complete`, `received`, `missing[]`, `kept` |
| `sync/keys/put` | admin | `device`, `box` (≤ 8 KiB) | key delivery for an active device (contract 6.7.1) |
| `sync/keys/get` | yes | `{}` | `box` or null, the caller's own slot only |
| `sync/snapshot/get` | yes | `{}` or `part` | `snapshot` (or null), `cursor`, `parts`, `bytes`, `sha256`, `part` |
| `sync/pair/post` | no | `rendezvous`, `slot` (`req`/`acc`), `box` (at most 8 KiB) | write-once: `pairing_slot_used` 409 |
| `sync/pair/get` | no | `rendezvous`, `slot` | `box` or null; `acc` is deleted when read |

`sync/blobs/put|get` are reserved by the contract and answer 404. Two-segment routes are only reachable at their canonical
path (`sync/group/create`, never `sync/group-create`).

Headers: `X-Project-Key` (public key with `sync.use`), `X-Installation-Key` (64 hex, used for the licence check and limits),
`X-Hardware-Fingerprint` (optional, passed to the licence service), `X-Sync-Group`, `X-Sync-Device`, `X-Sync-Timestamp` (ms),
`X-Sync-Nonce` (16 bytes base64url), `X-Sync-Signature` = Ed25519 over

```
WQS1-REQ\nPOST\n<path as sent>\n<group>\n<device>\n<timestamp>\n<nonce>\n<sha256 hex of the body bytes>
```

## Order of checks (every request)

1. Gateway: project and app (archived 410, unknown 404), CORS for web apps, outer per-address guard (3000 a minute; behind a
   proxy all clients may share an address, so this is only a guard), an address that failed 30 sync requests before the
   device signature in the current minute is refused (`too_many` 429), canonical path, `application/json`, `Content-Length`
   against the route's limit, public key holding `sync.use` (`denied` 403; server keys can never hold it), web origin,
   Ed25519 available (else `unavailable` 503). Metering (A2, since 23 Dec 2026): sync never uses the app's shared daily
   `requests` allowance. Signed requests are counted on `sync` (100,000 a day per app) and the app budget (1200 a minute)
   only **after** the device signature is accepted; the unsigned pairing routes on `sync.pair` (2,000 a day per app).
2. Kill switches (all routes except `status`): `sync_disabled` / `relay_disabled` 503 with `Retry-After: 3600`,
   `protocol_mismatch` 422 when `sync_min_protocol` is above 1 or invalid.
3. JSON body (`invalid_json` 400). Pairing routes stop here and apply their own limits.
4. Device signature: headers well formed (`bad_signature` 401), timestamp within 5 minutes of the server (`clock_skew` 401),
   group and device registered for **this app** (`unknown_device` 403, the same answer for an unknown group, so nothing is
   learnt about which groups exist), signature (`bad_signature` 401), nonce not seen for this device in the last 10 minutes
   (`replayed_request` 401; claimed atomically by a primary key).
   The device must belong to the space through **this** app (origin), else `unknown_device` 403.
5. Membership: revoked device `device_revoked` 403. Then the per-device (600 a minute) and per-group (3000 a minute) limits,
   keyed by the verified ids (`rate_limited` 429 with `Retry-After`).
5b. Licence freshness on `devices/list`, `push`, `pull`, `ack`, `snapshot/put`, `snapshot/get`: the device's last licence
   confirmation must be younger than 24 hours, else `hello_required` 428.
6. The route, which only ever touches rows of the group row found in step 4.

## Storage

A separate SQLite file, `writable/cloud/sync.sqlite` (mode 0600, created on the first sync request), not the MySQL console
database and not the per-environment stores, because:

* the mailbox can hold hundreds of MiB of opaque bytes, which must not bloat the console database or its phpMyAdmin exports;
* an environment backup or restore must never rewind a sync group (the contract forbids rolling devices back);
* no MySQL import is needed to deploy, and the same code runs on every host.

Migrations are numbered (`PRAGMA user_version`), additive (`CREATE ... IF NOT EXISTS` only), each in one transaction, safe to
run again or concurrently. Version 1:

| Table | Holds | Keys and indexes |
|---|---|---|
| `sync_groups` | one row per (project, app, group id): `next_cursor`, `floor`, `used_bytes`, times | `UNIQUE(pid,app,gid)` |
| `sync_devices` | id, Ed25519 public key, platform, admin, revoked, ack cursor, last seen | `PK(grp,device)` |
| `sync_entries` | envelope bytes, cursor, replica, seq, author, SHA-256, size, time | `PK(grp,cursor)`, `UNIQUE(grp,replica,seq)`, `(grp,at)` |
| `sync_uploads`, `sync_parts` | snapshot uploads (staging and kept) and their parts | `PK(upload,idx)`, `(grp,device)` |
| `sync_snapshots` | the kept snapshot of each group | `PK(grp)` |
| `sync_pairs` | pairing boxes | `PK(pid,app,rendezvous,slot)`, `(at)` |
| `sync_nonces` | (scope, device, nonce, time) | `PK(scope,device,nonce)`, `(at)` |
| `sync_settings` | retention days, quota per group, quota per app | `PK(pid,app)` |
| `sync_usage` | per app and UTC day: requests, errors, bytes in and out | `PK(pid,app,day)` |
| `sync_counters` | group creations per installation per day (bucket is an HMAC, never the key) | `PK(bucket,day)` |
| `sync_meta` | `last_purge_ms` | |
| `sync_links` (v2) | sync links: (pid, app) → host | `PK(pid,app)`, `(pid,host)` |
| `sync_keys` (v2) | key deliveries, newest per device | `PK(grp,device)` |

Version 2 adds those two tables and the columns `sync_devices.origin`, `sync_devices.licence_ms`, `sync_uploads.done_ms`
(existing devices get their group's app as origin and must say hello once). It runs by itself on the first sync request after
deploying; a re-run is a no-op.

Pushes run all checks and signatures first, then insert in one `BEGIN IMMEDIATE` transaction that re-checks positions and
quotas. Puts are idempotent by (replica, seq): same hash = `duplicates`, different hash = `equivocation`.
The console database schema is not changed (tested).

## Limits

| Limit | Value | Where |
|---|---|---|
| Body, `push` and `snapshot/put` | 9 MiB (`SyncRelay::BODY_LARGE`) | only these two routes; every other gateway limit is unchanged |
| Body, `pair/post` / other sync routes | 16 KiB / 64 KiB | |
| Envelope | 1 MiB (`too_large` in `rejected`) | |
| Push | 50 envelopes, 6 MiB decoded (`too_large` 413) | |
| Pull | 200 per page, and at most 6 MiB per answer (then `more`) | the byte cap keeps PHP inside 128M |
| Snapshot | 64 MiB in at most 16 parts of 4 MiB; one-part uploads up to the body limit | |
| Group | 256 MiB of batches (owner setting 16..1024) → `group_quota` per batch | |
| App | 512 MiB of batches and snapshots of all groups (owner setting 16..4096) → `group_quota` | |
| Devices | 4 per group: 1 Windows, 3 Android | |
| Retention | 30 days (owner setting 1..365) | |
| Licence | a confirmation lasts 24 hours on data routes | `hello` renews it |
| Pairing | box 8 KiB, slot lives 5 minutes, 500 live slots per app, 20 writes a minute per rendezvous, 30 per installation (or address), 120 reads a minute per rendezvous | |
| Rates | 600 a minute per device, 3000 per group, 10 new groups per installation a day, 500 groups per app | |

## Switches (kill switches)

Remote Config keys of the environment, read by the apps and enforced by the relay on every request: `sync_enabled` (bool),
`sync_relay_enabled` (bool), `sync_min_protocol` (number). **A missing key is off.** They are resolved for the app as the
gateway resolves config (app slug and the app's registered platform), so targeting rules apply.

Console, Sync: **Edit switches** publishes the three keys in one step (a new config revision, also written into the draft;
other draft edits stay unpublished; audited `sync-switches`). **Turn sync off now** is one confirm.

### Runbook: stop sync fast

1. Console, Sync, **Turn sync off now**. Every route except `status` answers `503 sync_disabled` from the next request on.
   Devices keep working offline; nothing is deleted. Same button flow to turn it on again.
2. Console unreachable: File Manager, API root, `.env`, add the line `sync.disabled = true`. Takes effect on the next request.
   Remove the line to undo.
3. Stop internet sync only (devices on the PC's Wi-Fi keep syncing over LAN): Edit switches, untick **Relay on**.
4. One business only: Sync, the group row, **Delete group…** (owner password). Its mailbox, snapshot and devices are erased.

## Licence

A group needs a server-confirmed licence or active trial of the installation (`X-Installation-Key`), through the existing
licence service (`Licensing::access`, the same as `licenses/check`). Checked in the device's own app at `group/create`, `devices/add` and on
every `hello` (every session starts with `hello`), `licence_required` 402, and stamped. Data routes refuse a stamp older than
24 hours (`hello_required` 428), so a modified client that skips `hello` loses access within a day. The Licenses service must be
on in the environment. On expiry or revocation the next `hello` answers 402 and the device stops syncing; nothing is deleted.

## Purge

`SyncRelay::purge()`, idempotent and bounded: batches older than the retention (floor raised to the newest dropped cursor),
links of deleted apps, pairing slots after 5 minutes, nonces after 10 minutes, unfinished snapshot uploads after 1 hour, groups of apps that no longer
exist (asked one by one from the console database; if it cannot answer, nothing is deleted), usage rows after 90 days, then
`incremental_vacuum` gives space back.

Each scheduled run processes one page of up to 50 groups and 50 links. The relay saves cursors in sync_meta to rotate through idle groups too. A run removes at most 5,000 expired entries and 5,000 rows per age-based cleanup category, plus up to 50 abandoned uploads. Orphan group deletion remains atomic per group. SQLite quick_check still reads the database. Check the exit code and owner operations data for completion. A success covers one batch, and a backlog can require further runs.

There is no scheduler in this platform, so the relay runs it itself, at most every 15 minutes, after a sync request. A Plesk
Scheduled Task makes it independent of traffic (optional, daily is enough, safe any number of times):

```
php /home/almhdy24.com/api.almhdy24.com/sync-purge.php
```

Group delete (owner) and unlink (device) take effect immediately: unlink keeps only a tombstone (id, public key, revoked flag)
so the device is refused and its batches stay refused; its unfinished uploads and any snapshot it authored are deleted.

## Privacy and logging

The relay logs nothing of a sync request except, for an `equivocation`, the first 8 characters of the group and replica ids.
Bodies, envelope bytes, keys, nonces and signatures are never logged; tested by scanning the logs after the HTTP test.
Metering records sizes and outcomes only (`sync_usage`, plus the gateway's `sync` and `sync.pair` counters). The console shows counts, sizes and
the first 8 characters of group ids; no device ids, no names (the relay holds none), no content.

## Hosting settings

| Setting | Needed | Status on the host (`AGENTS.md`) | Action |
|---|---|---|---|
| PHP `sodium` (or `gmp`) | Ed25519 | not confirmed | `php preflight.php` prints it. Plesk PHP builds normally include sodium. Without either, every sync request is `unavailable` 503 and the Sync page says so |
| `post_max_size` | at least 10M | 50M | none |
| `memory_limit` | 128M is enough (measured: a full 8 MiB push and a 6 MiB pull each peak about 17 MiB above the request body) | 128M | none |
| `max_execution_time` | 30 s is enough (measured: a 50-envelope push takes about 1 s with GMP on a phone; sodium is much faster) | 30 | none |
| nginx `client_max_body_size` | at least 10m | not visible from PHP | Plesk, api.almhdy24.com, Apache & nginx Settings, Additional nginx directives: `client_max_body_size 16m;` if the check below fails |
| mod_fcgid `FcgidMaxRequestLen` (PHP runs as FastCGI) | at least 10485760 | not visible from PHP; the stock default is 128 KiB | Plesk normally sets it far higher; if the check below fails, raise it (Apache & nginx Settings, Additional Apache directives: `FcgidMaxRequestLen 16777216`) |
| Apache `LimitRequestBody` | 0 or at least 10 MiB | none in the shipped `.htaccess` | none |
| Proxy in front | none | | limits key on verified device and group, not on the address |

Check after deploying (no key, so nothing is stored; the gateway must answer its own JSON, not an HTML error page):

```
head -c 8800000 /dev/zero | tr '\0' ' ' > /tmp/big.json
curl -s -o - -w ' %{http_code}\n' -H 'Content-Type: application/json' --data-binary @/tmp/big.json \
  https://api.almhdy24.com/api/v1/projects/<project>/envs/<env>/apps/<app>/sync/push
```

Expected: `{"ok":false,"code":"denied",...} 403`. An HTML 413 or 500 means a web-server ceiling above must be raised.

## Deploy checklist (do not deploy without the owner)

Zips: `dist-zip/api-sync-rc2-patch-*.zip` (every API file that differs from `main`, so it also carries the storage budget and
app lifecycle work this branch is built on) and `dist-zip/panel-sync-rc2-*.zip` (the whole console), each with a `.sha256`.
Built by `tools/make-patch-zips main sync-rc2` (reproducible, files taken from git, guard run).

Production is **not** empty: Waraqatak 1.6.2 already uses this Cloud (licences, config). So:

1. **Baseline.** File Manager: download the API root (`/home/almhdy24.com/api.almhdy24.com`) as a zip **without** `.env`,
   `writable/` and `vendor/` if possible (the tool refuses to read `.env`, `owner.php` and `writable/` anyway). Unpack it on the
   phone and run `tools/live-diff <folder> --all-baselines`. Note: the closest commit; "changed on the server" (hotfixes made
   on the server: keep a copy, they must be redone or merged); "LOSES SERVER EDIT" lines (the patch would overwrite them: stop
   and merge first); the MySQL steps for that baseline.
2. **Back up:** `writable/cloud/` (owner.php, every `*.sqlite`, including `sync.sqlite` if present), the MySQL console export
   (phpMyAdmin, Export), the current API and panel files.
3. `sha256sum -c` both `.sha256` files, then `python3 tools/zip-guard.py <zip>` on both: `GUARD OK`.
4. **Preflight** as in "Preflight without SSH": every line PASS, Ed25519 AVAILABLE. Delete the task.
5. **MySQL** (phpMyAdmin, SQL tab, console database selected): exactly the steps `live-diff` printed for the baseline. If the
   baseline is `main` (d57ed06): re-import `control-mysql.sql` (creates the new tables only), then
   `migrations/2026-12-21-app-lifecycle.mysql.sql`, then `migrations/2026-12-22-storage-budget.mysql.sql`, then
   `migrations/2026-12-23-key-meta.mysql.sql` (API key labels; keep the `.rollback` files). Preflight then lists any
   table or column still missing. The sync relay itself needs no MySQL change; its migration 2 runs inside `sync.sqlite` on the first sync
   request.
6. Extract the API patch over the API root (keep `.env`, `writable/`, `vendor/`). Then the panel zip into the panel root;
   hard-refresh the console.
7. Smoke: `curl https://api.almhdy24.com/api/v1/health`; the body-size check above (403 `denied` JSON); the Waraqatak app
   1.6.2 still checks its licence and reads config (open it once); Console, Sync shows "No app uses sync yet".
8. Optional: Scheduled Task, daily, `sync-purge.php`.

### After deploying (owner, in the console)

1. Project settings: Licenses on (already on for Waraqatak).
2. Apps: on **both** `waraqatak` and `waraqatak-windows`, Edit, tick `sync.use` (password). Existing keys do **not** gain it.
3. API keys: for each of the two apps, a new **public** key with `config.read`, `licenses.use`, `sync.use` (plus whatever
   the current key has); ship it in the build that has sync. Revoke the old keys only after every user has updated.
4. Trials or licences: each device is checked in its own app, so trial settings (feature `sync`) or licences must exist in
   both apps.
5. Sync page, app **Waraqatak Windows**, **Sync link**, Link to another app: `waraqatak` (password). Do this **before** any
   Windows device creates a group (a linked app may not have groups of its own).
6. Sync page (any app): Edit switches, Sync on, Relay on, minimum protocol 1, Save and publish.
7. Test with the PC and a phone; then on the Sync page of `waraqatak`: one group, two devices; delete the test group.

### Rollback

Turn sync off (above). To remove the code, copy back the previous API and panel files; `sync.sqlite` can stay (nothing else
reads it) or be deleted after a backup to erase all relay data. Revoke keys holding `sync.use` if the app must lose access.

## Preflight without SSH

The host has no SSH. `preflight.php` and `sync-purge.php` live in the API root, outside the web document root (`public/`), and
both answer 404 to anything but the PHP command line, so neither can become a public diagnostic page. Run preflight once as a
Plesk Scheduled Task:

1. Plesk, Websites & Domains, api.almhdy24.com, **Scheduled Tasks**, Add Task.
2. Task type **Run a PHP script**; Script path `/home/almhdy24.com/api.almhdy24.com/preflight.php`; PHP version: the one the
   API domain uses (check PHP Settings of api.almhdy24.com, it can differ from almhdy24.com); Run: **Cron style** with a date
   that never comes soon (for example `0 3 31 2 *`), so it never runs by itself; Notify: do not notify.
3. Save, then select the task and **Run Now**. Plesk shows the output in the dialog: every line must be PASS, and the Ed25519
   line must say AVAILABLE. With `database.default.*` in `.env` (production: the console database is MySQL) preflight
   checks `pdo_mysql`, the connection (credentials are never printed) and that every table and column of
   `app/Cloud/control-mysql.sql` exists; a forgotten migration is listed after `missing:`. Without it, it checks
   `writable/cloud/control.sqlite` as before.
4. Delete the task right after. Do not copy `preflight.php` into `public/` or any web folder, and never make a web wrapper for
   it.

The optional daily `sync-purge.php` task is created the same way with a daily schedule.

## Tests

* `php test/sync-relay.php` (about 8 s on a phone): crypto vectors, `request_signing.json`, all 14 steps of
  `relay_cases.json`, every route, push rules and quotas, signature, replay, stale time, rate limits, each kill switch,
  licence, IDOR between groups and apps, pairing (write-once and read-once raced by six real processes each), retention, floor
  and purge, owner actions, scopes, migrations (fresh, re-run, half-made file, copy of a live file, console schema unchanged).
  `EC_ED25519=gmp|sodium` forces a signature backend; CI runs both.
* `php test/sync-gateway.php`: the same API under `php -S` through `Gateway.php`: gateway order, the 13 paths, licence via a
  real trial, published switches, `.env` brake, `Retry-After`, `Idempotency-Key`, metering, CORS, clean logs.
* Vectors are copied in `test/fixtures/sync/` with their SHA-256 (see its README): `crypto.json`, `request_signing.json`,
  `relay_cases.json` (19 steps, licence freshness included), `snapshot_parts.json` (27 steps).
* `test/interop/` (test only, refused by the zip guard): the real `waraqatak_sync` package at rc.2 against the real relay
  under `php -S`, two linked apps, 15 steps (pairing, two-way, three devices, multi-part snapshot, `hello_required`,
  duplicate and dropped push, 429, rotation with key delivery and unlink, kill switches incl. an archived host, expired
  licence in the device's own app, offline beyond retention, owner unlink). CI runs it with sodium and with GMP.
