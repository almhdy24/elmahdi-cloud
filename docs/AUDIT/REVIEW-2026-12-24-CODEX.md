# A. Verified technical findings

## Executive assessment

**Elmahdi Cloud can retain its current PHP/CodeIgniter, MySQL and SQLite architecture for the next stage of growth.** The repository does not establish that a different hosting architecture is necessary.

The most important finding is that **MySQL writes are globally serialized across applications**. This is a more significant architectural constraint than the individual daily counter rows identified in the first audit.

The second major finding is that the platform has several useful reliability mechanisms already, but their guarantees are narrower than some documentation suggests.

This was a static, read-only review. I inspected source, schemas, migrations, maintenance scripts, SDK implementations, documentation and relevant test sources. I made no file changes, executed no tests or migrations, contacted no network services and performed no deployment.

**Reference convention:** Cloud PHP filenames below are relative to `api.almhdy24.com/app/Cloud/`. `Gateway.php` is under `api.almhdy24.com/app/Controllers/`. Maintenance scripts are relative to `api.almhdy24.com/`. SDK filenames are relative to `sdk/dart/lib/`.

## A1. Verdict on the seven original claims

| # | Verdict | Verified finding |
|---|---|---|
| 1 | **Confirmed for normal application services** | All normal app routes enter `Gateway::run()`, which opens the console database before service dispatch. A failed connection produces a 503. Liveness is independent, and some requests can fail earlier for unrelated reasons. |
| 2 | **Confirmed** | The configured MySQL path constructs a new PDO object without persistent connections. |
| 3 | **Partly true** | Successful reservations update daily metric rows inside transactions. Some update multiple rows. A global MySQL named lock additionally serializes these transactions across apps. |
| 4 | **Partly true** | Both timeout values are confirmed. No WAL configuration was found. Actual production journal modes remain unknown. Some locking errors become `503 busy`, while other errors can become `503 unavailable`. |
| 5 | **Partly true** | File-backed rate limiting and cross-app IP buckets are confirmed. The shared app-minute budget covers normal app services and metered sync, with exceptions such as signed file downloads. |
| 6 | **Partly true** | Core and sync counters exist. A scoped public key can consume applicable allowances, including core. Signed sync has additional requirements. Core consumption also reduces the ordinary services' remaining daily allowance. |
| 7 | **Partly true** | The traffic estimates are plausible planning scenarios. The estimate of 8–12 queries understates the current fully migrated MySQL request path. Neither estimate is a production measurement. |

### 1. Console database dependency — High

The normal request path is:

```text
Gateway::run()
  ├── Read owner.php
  ├── Acquire shared gate.lock
  ├── Control::open()
  ├── StorageBudget::apply()
  └── Gateway::appClient()
        ├── Projects::find()
        ├── Platform::app()
        ├── Projects::authorize()
        ├── Meter::reserve() / reserveCore()
        └── Service implementation
```

Sources: `Gateway.php:70–114,257–306`, `Control.php::open()`, `Projects.php:87–112`, `Platform.php:38–51`.

`Control::open()` selects MySQL when the database hostname is configured. It selects SQLite when that configuration is absent. It does **not** automatically switch to SQLite when MySQL fails.

| Service | Additional dependency after normal console authorization |
|---|---|
| Config and flags | Published releases in the console DB, then `Flags::resolve()` and `Flags::gate()` |
| License checks | Console licenses, installations and trials, plus an opened SQLite authentication store |
| Authentication | Environment or app SQLite store |
| Database and local storage | Environment or app SQLite store |
| Sync | Separate `sync.sqlite`, console configuration, metering and applicable license checks |
| Events | Console usage and analytics tables |

Sources: `Gateway.php:307–339,385–406,501–580`, `Projects.php::published()`, `Projects.php::storeFor()`, `Licensing.php::access()`, `Trials.php::grant()`, `Identity.php::subject()`.

**Additional finding:** Even an installation-only license check without an access token opens the authentication SQLite store before reaching the license branch. An unavailable authentication file can therefore prevent a license check that would otherwise only need console data.

Source: `Gateway.php:337–339,385–406`.

The health endpoints have different behavior:

- `Gateway::health()` returns liveness without opening the database.
- `Gateway::ready()` calls `Health::ready()`, which checks the console and writable directory, caching success or failure for three seconds.

Sources: `Gateway.php:44–62`, `Health.php:12–26`, `docs/API.md:11`.

### 2. MySQL connections — Medium

`MysqlStore::__construct()` creates a PDO connection with native prepared statements, a five-second connection timeout and a session `wait_timeout` of 60 seconds.

There is no `PDO::ATTR_PERSISTENT` setting.

It also executes session initialization and checks `information_schema.tables` for the `projects` table.

Source: `MysqlStore.php:22–44`.

The practical concern is simultaneous requests holding connections. Synchronous provider calls can extend request lifetime considerably. `ProviderHttp::send()` permits up to 25 seconds for some transfers, 15 seconds for AWS-style requests and six seconds for Resend.

Source: `ProviderHttp.php:9–21`.

Persistent connections are not justified by the evidence. On a constrained FastCGI host, retaining idle connections could consume an unknown MySQL connection allowance.

### 3. Global transaction serialization — High

**This is the most important issue missed by the first audit.**

`MysqlStore::atomic()` uses:

```sql
SELECT GET_LOCK('elmahdi-cloud-control', 5)
```

It then begins a transaction, executes the callback, commits or rolls back, and releases the named lock.

Sources: `MysqlStore.php:19,120–137`.

The lock name contains no project, application or metric identifier. Consequently, callers using `atomic()` on the same MySQL server compete for the same lock.

Examples include:

- Request reservations and usage corrections — `Meter::reserve()`, `finish()`, `refused()`.
- Event counting and analytics — `Meter::events()`, `EventInsights::record()`.
- License redemption and trial creation — `Licensing::redeem()`, `Trials::start()`.
- Owner changes and environment backups — `Projects::handle()`, `Projects::apply()`.
- Idempotency reservations — `Idempotency::run()`.

This does not serialize every SQL statement. It serializes the operations using this transaction wrapper.

#### Particularly expensive interaction

`Projects::handle()` wraps its ordinary owner actions in `atomic()`. The `backup` branch inside `apply()` iterates stores and invokes `snapshotStore()`.

Sources: `Projects.php:370–392,508–519,269–280`, `Store.php:78–85`.

Consequently, a manual environment backup can hold the console's global transaction lock while SQLite databases are copied and checked. A sufficiently long backup can cause unrelated application reservations to exceed the five-second lock wait.

This is a credible failure mechanism, although I could not establish whether it has occurred in production.

### 4. SQLite concurrency — Medium, potentially High for sync

| Property | Environment/app stores | Sync relay |
|---|---|---|
| File selection | Shared or app-specific | One `sync.sqlite` |
| Busy timeout | 750 ms | 5,000 ms |
| Write transactions | `BEGIN IMMEDIATE` | `BEGIN IMMEDIATE` |
| WAL enabled by code | No | No |
| Foreign keys | Enabled | Disabled |
| Space management | Page-count limit | Incremental vacuum on new databases |

Sources: `Projects.php:24–34`, `Store.php:13–23,50–61`, `SyncDb.php:65–86,135–146,164–166`.

No explicit journal-mode configuration was found in the inspected Cloud PHP or SQL files. Fresh databases would ordinarily use SQLite's default rollback journaling. Existing files could have retained a different mode.

`Gateway::run()` explicitly maps PDO exceptions containing `database is locked` to `503 busy`. Other unexpected exceptions become `503 unavailable`.

Source: `Gateway.php:96–108`.

`SqliteDatabase::documents()` already distinguishes ordinary document reads from writes. Writes use the transactional `write()` helper.

Source: `SqliteDatabase.php::write()`, `documents()`.

Sync deserves separate attention. Authentication records nonces and updates device activity. Even a signed read can therefore cause SQLite writes.

Sources: `SyncRelay.php:175–215`, `SyncDb.php::usage()`.

WAL could improve reader/writer concurrency. It would not remove SQLite's single-writer constraint.

### 5. Rate limiting and resource isolation — High

`Budget::bump()` hashes the group and client identity into one of 256 files, uses `flock()`, removes expired entries and rewrites JSON.

Each file retains at most 256 entries. Lock acquisition retries up to 60 times at five-millisecond intervals. When a file exceeds its entry limit, older entries can be discarded.

Source: `Budget.php:33–68`.

Current limits include:

| Bucket | Limit per minute | Isolation |
|---|---:|---|
| Public request without installation header | 120 | IP across apps |
| Public guard with valid-format installation header | 1,200 | IP across apps |
| Public installation | 120 | Project + app + installation |
| App | 1,200–20,000 nominal range | All participating services of the app |
| Sync outer guard | 3,000 | IP across apps |
| Failed sync authentication | 30 | IP across apps |
| Downloads | 45 | IP across apps |

Sources: `Gateway.php:25–28,42,140–143,263–275,306,501–525,626–650`.

The effective app-minute calculation is:

```text
max(1200, min(20000, floor(daily × 10 / 1440)))
```

With the current maximum daily allowance of 1,000,000, the highest attainable result is **6,944 requests per minute**, despite the nominal 20,000 clamp.

Sources: `Gateway.php::appMinute()`, `Platform.php:9–10,154`.

Three important consequences follow:

1. Heavy sync or event traffic can exhaust the same app-minute bucket used by license and config calls.
2. Different apps can interfere through shared IP buckets.
3. The daily reservation occurs before the app-minute check. A request subsequently refused by the minute limit can already have consumed daily capacity.

Source: `Gateway.php:300–306,522–526`.

`app/Config/App.php:184` defines an empty default `proxyIPs` array. The actual deployed proxy configuration requires verification. Incorrect client-address handling behind nginx could collapse many users into one IP bucket.

### 6. Daily quotas and public credentials — High

`Meter::reserveCore()` checks `requests.core` and additionally increments `requests`.

Sources: `Meter.php:24–32,44–64`, `Gateway.php:300–306`.

For an app with a daily allowance of 100,000:

| Traffic | `requests` | `requests.core` |
|---|---:|---:|
| 60,000 ordinary requests | 60,000 | 0 |
| Then 40,000 core requests | 100,000 | 40,000 |
| Another ordinary request | Refused | — |
| Another core request | Accepted | 40,001 |

Isolation is therefore asymmetric. Ordinary daily consumption cannot directly exhaust the core daily counter. Core consumption can exhaust the ordinary allowance.

Furthermore, licenses, config and flags share the same core bucket. Non-admin redemption and trial operations also enter it.

The normal scoped public credential is sufficient to reach reservation on applicable public routes. Installation headers are not universally required before that reservation.

Sources: `Projects.php::authorize()`, `Gateway.php:263–306,385–406`.

Sync has separate daily counters:

- `sync` — 100,000.
- `sync.pair` — 2,000.

Sources: `Gateway.php:18–20,522–526`, `SyncRelay.php:98–114`.

The earlier audit's claim that all sync requests consume ordinary daily capacity before signature verification is outdated. However, signed group creation is metered before its subsequent license validation, and unsigned pairing has its own allowance.

Sources: `SyncRelay.php::authenticate()`, `handle()`, `createGroup()`.

The statement in `docs/API.md:42` that other traffic can never lock out core reads is too broad because shared minute limits, workers, database locks and IP guards remain.

### 7. Query count and capacity estimates — Medium

A fully migrated config request performs substantially more work than its business logic suggests.

Approximate static count for a successful MySQL config request:

| Operation | SQL statements or transaction commands |
|---|---:|
| Session initialization and schema check | 2 |
| Storage-budget checks and calculations | 9 |
| Project lookup | 1 |
| Platform installation check, storage-limit check and app lookup | 3 |
| Key authorization and metadata | 3–4 |
| Core reservation, named lock and transaction commands | 7–8 |
| Published release lookup | 1 |
| **Estimated total** | **26–28** |

Sources: `MysqlStore.php::__construct()`, `StorageBudget.php::apply()`, `figures()`, `settings()`, `diskSettings()`, `measured()`, `granted()`, `Platform.php::app()`, `Projects.php::authorize()`, `KeyMeta.php::touch()`, `Meter.php::reserveCore()`, `Projects.php::published()`.

This counts SQL execution and transaction commands, excluding separate native prepare protocol exchanges. Missing optional tables, periodic cleanup and key metadata updates change the count.

**A config ETag hit still performs this work.** The 304 decision comes after authorization, metering, release loading and flag resolution.

Source: `Gateway.php:300–332`.

#### Existing indexes

The schema already contains appropriate indexes for many frequent lookups:

| Lookup | Existing index |
|---|---|
| Project/environment | `project_env` |
| App | Primary key `(pid, slug)` |
| Credential | `key_digest` |
| Published release | Primary key `(pid, revision)` |
| Daily usage | Primary key `(pid, app, day, metric)` |
| Usage retention/reporting | `usage_age`, `usage_range` |
| License owner | `license_owner` |
| Installation | `installation_access`, `license_credential` |
| Trial claims | Primary key `(pid, app, kind, digest)` |

Source: `control-mysql.sql:8–29,44–52,68–72,127–144,191–194`.

`Licensing::grants()` combines a left join with several alternative predicates covering device, account and hardware matching. Its actual execution plan deserves measurement as license counts grow.

Source: `Licensing.php:162–185`.

There is insufficient evidence to justify adding speculative indexes.

## A2. Additional reliability findings

### SDK caching is incomplete — High

`CloudApp.config()` maintains an in-memory ETag and cached result. It still performs a network request and returns cached data only when the server responds with 304.

`CloudLicenses.check()` performs an online POST. No persistent offline license validation was found in this SDK implementation.

Sources: `elmahdi_cloud_app.dart:43–50,104–114`, `elmahdi_cloud.dart:239–240,279–313`.

`CloudAuth` already implements bounded retry, jitter, `Retry-After` handling and idempotency-aware behavior. The config and license clients do not provide equivalent handling.

Sources: `elmahdi_cloud_auth.dart:27–41,70–124`, `elmahdi_cloud_app.dart:75–100`, `elmahdi_cloud.dart:282–313`.

The current SDK repository does not establish exactly what Waraqatak 1.6.2 implements independently.

### Storage-budget calculation runs on unrelated requests — Medium

`StorageBudget::apply()` runs before service dispatch. When the relevant schema exists, it reads settings and disk measurements and calculates granted storage across apps.

Sources: `Gateway.php:92–94`, `StorageBudget.php:58–86,118–135,226–241`.

This happens even for config, flags and license checks. Failures are swallowed and previous limits apply.

### Analytics can extend global lock contention — High under bursts

`Meter::events()` permits batches of up to 25 events. `EventInsights::record()` opens another transaction involving property checks, version aggregation, activity and retention work.

Sources: `Meter.php::events()`, `EventInsights.php:88–151`.

Insights are best-effort, but the request still waits for the work or its failure. The existing global transaction lock makes expensive analytics capable of delaying unrelated reservations.

### Refusals themselves consume resources — Medium

On a 429, the gateway attempts another metering transaction and invokes owner alerts. Alerts can perform database queries and synchronous email delivery.

Sources: `Gateway.php:103–109`, `Meter.php::refused()`, `OwnerAlerts.php:44–69`.

This adds work during overload. The alert mechanism also depends on the same database whose availability may be impaired.

### Sync maintenance is only partially bounded — High at scale

The gateway periodically invokes `SyncRelay::purge()` from normal request processing.

The entry deletion budget is bounded, but the function initially loads all groups and can perform per-group transactions. Other cleanup categories are not subject to the same entry budget.

Sources: `Gateway.php:572–580`, `SyncRelay.php:741–795`.

The standalone `sync-purge.php` performs up to 20 rounds of 5,000 entries and prints an integrity result. It also requires an available console database.

At larger group counts, request-triggered maintenance could introduce significant latency.

### Off-host backups exist, but restore assurance is incomplete — High

The implementation already provides:

- Consistent individual SQLite copies using `VACUUM INTO`.
- Streaming MySQL export to JSON lines.
- Chunked encryption.
- Encrypted manifests with plaintext hashes.
- R2 uploads and age-based retention.
- Protection against overlapping offsite jobs.

Sources: `offsite-backup.php:15–106`, `Offsite.php::encryptFile()`, `decryptFile()`, `run()`, `docs/OFFSITE-BACKUP.md`.

Remaining gaps:

1. MySQL tables are exported sequentially without an explicit consistent-snapshot transaction.
2. Missing expected MySQL tables are silently skipped.
3. Several export writes are not checked for complete success.
4. Repeated backups on the same UTC day reuse object names. An interrupted repeat can leave an earlier manifest alongside partially replaced objects.
5. The backup job's `offsite.lock` does not coordinate with the gateway's `gate.lock`.
6. `tools/offsite-decrypt.php` decrypts individual files. The documented MySQL restoration remains a manual import procedure.
7. R2 application objects and `.env` are excluded.
8. The backup includes `sync.sqlite`, while `docs/SYNC_RELAY.md:88–94` prohibits ordinary environment restoration from rewinding sync groups.

Sources: `offsite-backup.php:18–52`, `Offsite.php:112–150`, `tools/offsite-decrypt.php:5–12`, `docs/OFFSITE-BACKUP.md:7–18,41–50`.

Individual SQLite consistency does not establish a single consistent recovery point across MySQL, multiple SQLite stores and external objects.

### Preflight has useful coverage with remaining gaps — Medium

`preflight.php` checks MySQL connectivity, expected tables and columns, SQLite capabilities, project/app file integrity, permissions and filesystem locking.

Sources: `preflight.php:28–109`, `SchemaCheck.php::expected()`, `missing()`.

`SchemaCheck::expected()` explicitly excludes indexes and constraints from its column extraction. Consequently, preflight can pass without establishing that all performance-critical indexes exist.

This matters because `Platform::installed()` explicitly checks for `usage_range`.

The inspected migrations include application lifecycle, storage budget, event insights, key metadata and owner alerts. Their rollback files drop the corresponding tables and would discard their contents.

Source: `app/Cloud/migrations/2026-12-21-*` through `2026-12-23-*`, `Platform.php::installed()`.

---

# B. Prioritized engineering roadmap

Severity describes the potential operational impact. The timing recommendations are engineering judgments based on the reviewed code, not measured hosting capacity.

## P0 — Before substantial growth

### R1. Remove the global MySQL lock from routine metering

**Severity:** High  
**Timing:** Before 20K, or immediately if lock-related 503s already occur.  
**Complexity:** Medium–High. Existing MySQL/InnoDB is sufficient.

**Current:** `MysqlStore::atomic()` globally serializes `Meter::reserve()`, `finish()`, `events()` and `refused()`.

**Problem:** Independent applications compete for one lock. Increasing daily quotas does not increase transaction concurrency.

**Solution:**

- Introduce a dedicated MySQL metering transaction method.
- Use InnoDB row-level locking or conditional atomic updates against the existing usage primary key.
- Handle first-row creation safely under concurrency.
- Lock multiple metrics in deterministic order.
- Preserve atomic cost reservations, daily boundaries and core accounting.
- Retain existing serialization for sensitive owner, licensing and other multi-record operations until individually reviewed.
- Move periodic usage cleanup to bounded maintenance.

**Risk and compatibility:** Incorrect implementation could overspend daily or AI budgets. Preserve all current public response fields, counters and error codes. Require concurrent reservation tests before rollout.

### R2. Establish recoverable backups

**Severity:** High  
**Timing:** Now, independently of install count.  
**Complexity:** Medium. Existing PHP CLI, Plesk Scheduled Tasks, MySQL and R2.

**Current:** `offsite-backup.php`, `Offsite::run()`, `tools/offsite-decrypt.php`, `docs/OFFSITE-BACKUP.md`.

**Problem:** Successful upload does not establish a complete, internally consistent and restorable backup.

**Solution:**

- Enable and verify the existing daily scheduled backup.
- Use a consistent MySQL snapshot for InnoDB export.
- Reject missing required tables, short writes and incomplete exports.
- Use a unique run directory beneath each date.
- Publish the manifest last and retain the previous successful run.
- Record backup completion time, duration, counts and total bytes.
- Add a streaming, CLI-only MySQL restoration utility with schema validation.
- Perform a complete disposable restore drill.
- Keep an independent offline copy of the encryption key and required environment configuration.
- Define separate disaster recovery for sync and application R2 objects.

**Risk and compatibility:** MySQL snapshots can retain transaction history during lengthy exports. Temporary disk usage must be checked. Preserve the ability to decrypt existing backup formats.

### R3. Protect critical traffic from other services

**Severity:** High  
**Timing:** Before 20K.  
**Complexity:** Medium. Existing file buckets and MySQL counters.

**Current:** `Gateway::appMinute()`, `appClient()`, `sync()`, `Budget::bump()`, `Meter::reserveCore()`.

**Problem:** Shared minute limits and IP guards undermine daily quota isolation.

**Solution:**

- Carry separate minute budgets for license validation, configuration, ordinary requests and sync.
- Give events, uploads and other expensive operations explicit lower ceilings.
- Retain a generous aggregate emergency guard.
- Scope normal IP buckets by project/app and service, retaining a separate host-wide safety guard.
- Check relevant minute budgets before consuming daily allowances.
- Separate license validation from redemption and trial creation in internal accounting.
- Validate actual proxy/client address handling.
- Preserve current `requests` reporting and introduce additional internal metrics where necessary.

**Risk and compatibility:** Overly tight thresholds can penalize shared mobile networks. Existing clients without installation headers must continue working. Preserve `429`, existing codes and `Retry-After`.

### R4. Reduce database work on every request

**Severity:** Medium–High  
**Timing:** Before 20K.  
**Complexity:** Low–Medium. No new hosting service.

**Current:** `StorageBudget::apply()`, `Platform::installed()`, `MysqlStore::__construct()`, `KeyMeta::touch()`, `Projects::find()`.

**Problem:** Repeated schema probes, storage calculations and metadata reads consume database capacity on inexpensive endpoints.

**Solution:**

- Apply storage calculations only where a store limit or disk check is needed.
- Cache schema capabilities per request and optionally in a short-lived private file invalidated during upgrades.
- Replace repeated schema discovery with preflight-verified capabilities where safe.
- Avoid loading unused project draft data on runtime routes.
- Reduce key last-used bookkeeping frequency and SQL round trips.
- Avoid opening authentication SQLite for tokenless license reads when no other behavior requires it.
- Collect SQL counts and timings before and after.

**Risk and compatibility:** Stale capabilities or budget settings can produce incorrect behavior. Preserve authoritative key revocation, application state and quota checks.

### R5. Add operational monitoring and bounded maintenance

**Severity:** High  
**Timing:** Now to 20K.  
**Complexity:** Low–Medium. Plesk tasks and private status files.

**Current:** `Health::ready()`, `Health::check()`, `OwnerAlerts::refused()`, `Gateway::sync()`, `SyncRelay::purge()`, `sync-purge.php`.

**Problem:** Readiness does not establish backup freshness, sync integrity, worker availability or lock contention. Maintenance can occupy normal requests.

**Solution:**

- Schedule sync purge independently of traffic.
- Bound maintenance by groups, records and elapsed time, with a resumable cursor.
- Retain a small opportunistic fallback only when scheduled maintenance is stale.
- Write private success timestamps for scheduled tasks.
- Make failed integrity checks produce a failing CLI exit status.
- Add sampled timing and failure counters for database connections, named-lock waits, SQLite busy events, providers and per-service 429/503 responses.
- Configure independent availability monitoring and scheduled-task failure notification.

**Risk and compatibility:** Metrics themselves can become a write bottleneck. Sample and aggregate locally, with no request bodies, tokens or installation secrets. Keep public health responses minimal.

## P1 — Reliability and growth

### R6. Add persistent SDK caching and safe degraded behavior

**Severity:** High  
**Timing:** Next SDK/app release, ideally before 20K.  
**Complexity:** Medium. Requires updated clients.

**Current:** `CloudApp.config()`, `CloudLicenses.check()`, `CloudAuth` retry implementation.

**Problem:** Temporary database or network failure can prevent configuration retrieval and online license confirmation.

**Solution:**

| Operation | Recommended behavior |
|---|---|
| Config | Persist the last successful resolved result and ETag. Use a configurable freshness interval and bounded stale fallback. |
| Flags | Cache using the same targeting context as config. |
| License check | Introduce an optional server-signed, short-lived offline entitlement for previously verified grants. |
| Trial start and redemption | Require live authoritative validation. |
| Auth and data mutations | Preserve current authentication and idempotency requirements. |
| Sync | Preserve protocol checks, device revocation and license freshness. |

Cache configuration by project, environment, app, platform, version and installation targeting context. Avoid using the sensitive installation credential as a URL parameter.

Use bounded retry with jitter and respect `Retry-After`. Do not retry arbitrary mutations automatically.

Offline license validity must be limited by the original entitlement expiry and a deliberately chosen grace period. Explicit revocation or authoritative negative responses invalidate local entitlements.

**Risk and compatibility:** Offline access creates a bounded revocation delay. Cached maintenance or forced-update settings can become stale. Existing 1.6.2 clients retain their current behavior. New license fields must be optional.

### R7. Consider server-side last-known-good configuration

**Severity:** Medium–High  
**Timing:** 20K–50K, if outage measurements justify it.  
**Complexity:** Medium–High. Private filesystem only.

**Current:** `Gateway::run()`, `Projects::authorize()`, `Projects::published()`, `Flags::resolve()`, `Flags::gate()`.

**Problem:** Existing clients cannot benefit from future SDK improvements until updated.

**Solution:**

Create an opt-in fallback for public config and flags with:

- A private, integrity-protected snapshot of published configuration and minimal authorization metadata.
- Atomic replacement after successful publication or relevant permission changes.
- A short maximum stale age.
- Local rate limiting independent of MySQL.
- Correct per-request targeting and ETag generation.
- Explicit invalidation for disable, archive, trash and key revocation.
- A local emergency switch that disables fallback.
- Activation only for qualifying console availability failures.

Fallback should preserve the existing response shape and optionally add freshness metadata.

**Risk and compatibility:** Stale authorization is the main risk. If authorization or snapshot validity cannot be established, retain `503`. Do not use a stale configuration snapshot to authorize protected data, license mutations or sync operations.

I would defer server-side cached license decisions. Signed client entitlements provide a more controllable first step.

### R8. Shorten manual backup transaction scope

**Severity:** High  
**Timing:** Before large SQLite stores or 50K installs.  
**Complexity:** Medium. Existing filesystem and PHP.

**Current:** `Projects::handle()`, `apply()`, `snapshotStore()`, `Store::snapshot()`.

**Problem:** Manual database snapshots run inside the console's globally serialized owner transaction.

**Solution:** Split backup into short validation, snapshot work outside the MySQL transaction, and short finalization. Coordinate file replacement, app deletion and restoration using scoped locks and version checks.

Retain `VACUUM INTO`, integrity validation, rotation and existing response fields.

**Risk and compatibility:** Concurrent project changes could invalidate the original backup scope. Recheck the target before finalization. Preserve existing restore protections.

### R9. Introduce WAL selectively

**Severity:** Medium  
**Timing:** 20K–50K, conditional on measured SQLite contention.  
**Complexity:** Medium–High. Requires suitable local filesystem locking and disk headroom.

**Current:** `Store::__construct()`, `SyncDb::__construct()`, `Projects::apply()` restore branch, `offsite-backup.php`.

**Problem:** Rollback journaling can create reader/writer contention. Long sync waits can occupy PHP processes.

**Solution:**

1. Verify filesystem support and actual journal modes.
2. Pilot WAL on a disposable copy of the busiest database.
3. Measure read latency, writer contention and checkpoint behavior.
4. Enable per database during controlled migration.
5. Track WAL size and checkpoint progress.
6. Retain SQLite-aware snapshots.
7. Close connections and safely coordinate checkpoints and sidecar files before database replacement.
8. Tune busy timeouts using measurements.

**Risk and compatibility:** WAL introduces `-wal` and `-shm` files, additional disk requirements and restore complexity. Never copy only the main database file while committed data may remain in WAL. Keep a tested rollback-journal recovery procedure.

### R10. Limit slow operations and storage growth

**Severity:** Medium–High  
**Timing:** 20K–50K.  
**Complexity:** Medium. Existing PHP, file locking and R2.

**Current:** `ProviderHttp::send()`, `exchangeMany()`, `AppBackup::put()`, `StorageBudget::checkFree()`, `Store::snapshot()`.

**Problem:** Slow outbound requests and large SQLite snapshots share workers, memory and disk with core services.

**Solution:**

- Introduce small, nonblocking concurrency limits for expensive service categories.
- Keep outbound timeouts within a measured end-to-end request budget.
- Preserve capacity for lightweight requests by refusing excess expensive work early.
- Track local storage growth and snapshot duration.
- Use existing object storage for suitable large payloads.
- Consider an additive R2 backend for app backups only if local backup size becomes problematic.

**Risk and compatibility:** Application-level concurrency guards cannot reserve workers before PHP starts. Preserve existing local backup support and object ownership checks.

The concern matches `docs/AUDIT/REVIEW-2026-12-23.md:207`, which already explains why multi-gigabyte app backup quotas were deferred.

## B1. Capacity targets

The first audit assumes approximately 30–50% daily active installations and ten requests per active installation.

Source: `docs/AUDIT/REVIEW-2026-12-23.md:135–141`.

Using that assumption consistently:

| Installs | Estimated daily active | Requests/day | Average requests/sec | Illustrative 10× peak |
|---:|---:|---:|---:|---:|
| 20,000 | 6K–10K | 60K–100K | 0.69–1.16 | 7–12 |
| 50,000 | 15K–25K | 150K–250K | 1.74–2.89 | 17–29 |
| 100,000 | 30K–50K | 300K–500K | 3.47–5.79 | 35–58 |

The 10× peak is a planning assumption. Release-day bursts, polling, sync frequency and retry storms could produce substantially different demand.

At 500,000 daily requests, a hypothetical average of 26 SQL commands per request represents approximately 13 million commands per day. The actual service mix needs measurement.

### Minimum architectural requirements by stage

| Stage | Recommended minimum |
|---|---|
| **20K** | R1–R5. Start R6. Existing hosting remains a candidate subject to measured peak performance. |
| **50K** | Complete R6 and R8. Introduce R7, R9 and R10 where telemetry demonstrates the need. Review sync daily capacity separately. |
| **100K** | Demonstrate representative peak throughput, recovery and cross-app isolation. Reassess actual PHP, MySQL, SQLite and storage limits before increasing quotas. |

The fixed 100,000 signed sync requests per day deserve independent capacity planning. For example, 10,000 active syncing devices making ten signed requests daily would consume that entire allowance.

Source: `Gateway.php::SYNC_DAILY`.

### When additional infrastructure would be justified

None is justified solely by installation counts.

Reconsider the hosting architecture only if measurements establish one or more of the following after the preceding improvements:

- PHP workers remain saturated during representative legitimate traffic.
- MySQL connection exhaustion persists after reducing request duration and database work.
- Hosting CPU throttling prevents acceptable latency.
- SQLite single-writer contention remains excessive after transaction shortening and selective WAL.
- Backup or recovery requirements exceed available disk, execution time or hosting capabilities.

The immediate response should target the measured constraint. There is no demonstrated requirement today for Redis, queues, Docker, microservices or a VPS migration.

---

# C. Minimum viable reliability improvements

The smallest worthwhile first phase is:

| Priority | Work | Acceptance condition |
|---|---|---|
| 1 | Verify daily offsite backup and perform a disposable restore | Restored console and SQLite stores pass integrity and functional checks. |
| 2 | Add minimal request and maintenance telemetry | Connection failures, lock waits, SQLite busy errors, failed jobs and stale backups are distinguishable. |
| 3 | Remove global serialization from ordinary metering | Concurrent applications reserve independently without exceeding quotas. |
| 4 | Separate core minute budgets and correct reservation order | Ordinary traffic cannot consume the protected minute allowance. |
| 5 | Remove unrelated storage calculations and unnecessary SQLite opens | Config and tokenless license checks perform less unnecessary work. |
| 6 | Schedule bounded sync maintenance | Purge completion is observable without relying on user traffic. |
| 7 | Add persistent config caching in the next SDK release | Previously successful clients can start through a short outage within the chosen stale window. |

These correspond to R1–R6 above.

**Defer WAL conversion, persistent PDO, server-side license caching and infrastructure changes until measurements establish a need.**

---

# D. Recommended production architecture

```text
                 Waraqatak and other applications
                 ├── Persistent config cache
                 ├── Bounded retry + jitter
                 └── Optional signed offline entitlement
                                  │
                                HTTPS
                                  │
                        Plesk / nginx frontend
                                  │
                       PHP FastCGI / CodeIgniter
                                  │
                          Existing Gateway
                                  │
                    Early lightweight rate guards
                                  │
                ┌─────────────────┴─────────────────┐
                │                                   │
        Normal authoritative path           Limited degraded path
                │                                   │
          MySQL console DB                   Private config snapshot
          ├── Apps and keys                  ├── Explicit opt-in
          ├── Published config               ├── Short freshness bound
          ├── License grants                 ├── Authorization checks
          ├── Trials                         └── Config/flags only
          ├── Row-level metering
          └── Owner and analytics
                │
          Service dispatch
                │
       ┌────────┼────────────┬────────────────┐
       │        │            │                │
   Shared    Private      sync.sqlite      Existing R2
   SQLite    app SQLite   relay store      and providers
       │        │            │                │
       └────────┴────────────┴────────────────┘

                   Plesk Scheduled Tasks
                   ├── Encrypted offsite backup
                   ├── Bounded sync maintenance
                   ├── Usage retention
                   └── Private job health records

                   Independent availability monitoring
```

The existing storage layout remains intact. The main architectural change is reducing shared contention and performing expensive work outside routine request transactions.

**Failure policy**

| Failure | Expected behavior |
|---|---|
| Console unavailable | Existing 503 behavior for authoritative operations. Updated clients may use bounded cached data. |
| Config snapshot invalid or expired | Fail with existing unavailable behavior. |
| One app SQLite store locked | Return a bounded retryable failure for affected operations. |
| Sync database unavailable | Sync fails independently where possible. |
| External provider unavailable | Affected service fails within its timeout and concurrency budget. |
| Backup job fails | Preserve previous successful recovery point and notify owner. |
| Readiness fails | Report unavailable without exposing internal details. |

---

# E. Testing and deployment plan

All steps below are future work. No test or deployment was executed during this review.

## E1. Cheap local verification

Run one targeted command at a time, with synthetic data and isolated temporary storage.

| Area | Existing test sources to use |
|---|---|
| Metering and quotas | `test/meter.php`, `test/quota-isolation.php`, `test/scale-limits.php` |
| Rate limiting | `test/budget.php`, `test/shared-address.php`, `test/mail-budget.php` |
| Concurrency | `test/race.php` and a small two-client metering fixture |
| Config | `test/flags.php` |
| Licensing | `test/trial.php`, `test/licenses-admin.php` |
| SQLite and documents | `test/database.php`, `test/change-feed.php` |
| Sync | `test/sync-relay.php`, `test/sync-gateway.php` |
| Backups | `test/env-backup.php`, `test/offsite.php`, `test/offsite-script.php` |
| Operations | `test/health-ready.php`, `test/preflight.php`, `test/migrations.php` |
| Analytics and alerts | `test/event-insights.php`, `test/owner-alerts.php` |

Before running fixtures, confirm they use disposable databases. Several tests invoke `Control::init()`, whose MySQL initialization path can reset tables when explicitly enabled.

Sources: `Control.php::init()`, `MysqlStore.php::reset()`, `test/race.php`, `test/offsite-script.php`.

For future PHP edits, use `php -l` on touched files. Use synthetic provider adapters and the existing local offsite destination mechanism. Avoid browser automation and large load generators.

## E2. Required new regression cases

### Metering and isolation

- Two simultaneous requests attempting the final available allowance.
- Concurrent reservations for independent apps.
- Core and ordinary requests racing at quota boundaries.
- Failed minute admission without daily deduction.
- AI cost reservation and adjustment under concurrency.
- A slow manual backup overlapping an unrelated license check.
- UTC day rollover.

SQLite-only tests cannot establish MySQL row-lock correctness. Use a disposable MySQL schema when available.

### Outage and caching

- Console connection failure with previously cached config.
- Cold start without cached config.
- Expired, corrupted or mismatched cache.
- App disable, archive and key revocation.
- Account changes and installation identity changes.
- Explicit license denial replacing previously successful access.
- Existing Waraqatak-compatible requests without new headers.
- Correct behavior for `304`, `429`, `503` and `Retry-After`.

### SQLite and sync

- One writer and one reader using independent connections.
- Two writers attempting overlapping updates.
- Snapshot during an active write.
- Restore after clean database closure.
- WAL recovery and checkpoint testing on disposable copies only.
- Sync purge with multiple groups and no expired entries.
- Failure of console lookup during sync maintenance.
- Preservation of sync cursors and revocations across environment restore.

### Backup recovery

- Interrupted upload on a second run of the same day.
- Missing MySQL table.
- Truncated export.
- Insufficient temporary disk space.
- Incorrect encryption key.
- Manifest hash mismatch.
- Complete MySQL JSONL restoration into a fresh schema.
- Verification of owner credentials, encrypted connector recovery, license records and SQLite data.
- Separate treatment of sync disaster recovery.

## E3. Suggested operational acceptance targets

These are proposed initial engineering targets, subject to adjustment after baseline measurements.

| Metric | Initial target |
|---|---|
| Config and license server-side p95 | Under 300 ms during representative normal traffic |
| Core server-side p99 | Under 1 second |
| Unexpected core 503 rate | Below 0.1% during the measured peak |
| Cross-app quota interference | Zero in controlled regression cases |
| Quota overspend | Zero |
| Successful offsite backup age | Normally below 26 hours |
| Restore drill | Successful before substantial growth, then periodically |
| Backup recovery point objective | 24 hours initially |
| Recovery time objective | Establish from the first full restore drill |

Do not claim a 20K, 50K or 100K capacity guarantee until representative traffic satisfies agreed targets.

## E4. Owner-controlled deployment sequence

Follow `docs/SYNC_RELAY.md:215–280` and `AGENTS.md` production restrictions.

1. Record existing health, traffic, quota and storage baselines.
2. Verify an independent, restorable backup.
3. Confirm actual PHP settings, MySQL limits, client IP handling and available disk quota.
4. Apply any necessary additive schema changes through the owner's controlled process.
5. Run preflight and check required indexes separately.
6. Release monitoring and maintenance changes first.
7. Release database-work reductions.
8. Introduce row-level metering behind a reversible internal switch.
9. Introduce service-specific admission limits conservatively.
10. Release SDK caching independently.
11. Consider WAL only after a successful disposable migration and recovery rehearsal.

Keep the previous application release and configuration available. Prefer disabling a new implementation or restoring previous code during rollback. Avoid destructive rollback migrations that would remove newly collected data.

Preserve all existing public routes, required fields, response semantics and error codes for Waraqatak 1.6.2.

## Could not verify

- Actual HelioHost PHP worker, CPU, memory, MySQL connection and filesystem limits.
- Production `.env`, installed schema, indexes, SQLite journal modes and nginx client-IP forwarding.
- Actual daily traffic, peak concurrency, query timings, lock contention and service mix.
- Whether scheduled backups and purge tasks are enabled and succeeding.
- Whether a complete production-equivalent restore has ever succeeded.
- Waraqatak 1.6.2's exact embedded SDK, retry logic and offline license behavior.
- Runtime correctness or capacity through execution, since this review was strictly read-only and offline.