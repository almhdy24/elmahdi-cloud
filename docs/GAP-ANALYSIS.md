# Gap analysis: can an app run without its own backend?

Date: 2026-12-19, branch `api-hardening`. Honest status from reading the code. "Have" means the code exists **and** a test or the cited check exercises it. Anything without a test is "Partial". Priorities: P0 blocks launching a typical app of the owner's; P1 commonly needed; P2 nice to have.

Biggest finding (accounts and documents clients now added in this branch): the Dart SDK (`sdk/dart/lib/elmahdi_cloud.dart`, 235 lines) only wraps **licenses** and **storage**. Accounts, documents, config, events, notices, mail and AI are served by the API but have no SDK client, so every app would have to hand-write HTTP calls. That is the main P0.

| # | Capability | Status | Where | What the app developer still builds | Pri |
|---|---|---|---|---|---|
| 1a | Email/password accounts | Have (API) | `Identity.php`; `test/passwords.php`, `test/api.py` | UI | P0 |
| 1a2 | Email verification and password reset | Have (API) | `Identity.php` ops `request-*`, `verify`, `reset`; `test/passwords.php` covers single use, expiry, wrong purpose, session end after reset, no reply difference for unknown emails | SDK client | P0 |
| 1b | Refresh rotation with reuse detection | Have | `Identity::handle` refresh; `test/passwords.php` | nothing | P0 |
| 1c | Account deletion (self-service, removes documents, local files and R2 objects; failed R2 deletes are queued and retried) | Have (API) | `Identity::delete`, route `auth/delete-account`; `test/passwords.php`.  | SDK method; R2 cleanup | P0 |
| 1d | Session list and revoke | Have (API) | `Identity` ops `sessions`, `revoke`, `logout-all` | SDK client | P1 |
| 1e | Per-account login throttling | Partial | only per-IP (`identity` 12/min in `Gateway`) | accept brute force on one account from many IPs | P1 |
| 1f | Google sign-in, phone OTP, roles/claims, anonymous upgrade | Missing | none | everything | P1 (Google), P2 (rest) |
| 1g | Ban/disable and force logout from console | Have | owner actions `user` (enable/disable/disconnect); `test/owner.php` covers gating | nothing | P1 |
| 2a | Collections with typed schema, create/edit/delete/get/list, per-user ownership, revision check | Have | `SqliteDatabase::documents`; `test/database.php`; SDK `CloudDocuments` (`sdk/dart/test/auth.dart`) | nothing | P0 |
| 2b | Queries | Partial | one equality filter on one typed field, id order only, page size 20, document 12 KB | sorting, range, multi-field queries | P1 |
| 2c | Conflict response with current revision | Have | `stale` 409 carries `details.revision` and `details.current`; `test/database.php`, SDK test | nothing | P1 |
| 2d | Batch/transaction, counters, soft delete, import | Missing | none | everything | P2 |
| 2e | Export all of a user's data | Missing | none | everything (needed for privacy requests) | P1 |
| 3a | Local file upload, quota, type sniffing, signed links | Have | `Data::files`, `Gateway::download`; `test/storage.py` | SDK covers storage | P0 |
| 3b | File size | Partial | hard limit 1 MiB per file | photos from modern phones usually exceed it | P1 |
| 3c | Chunked/resumable upload, thumbnails, orphan cleanup | Missing | none | everything | P2 |
| 4 | Change feed for offline sync, tombstones | Have | `changes` op, 30 day tombstones, `reset` flag; `test/database.php`; SDK `CloudDocuments.changes` | the local cache | P1 |
| 5 | Remote config and flags with ETag, staged publish, rollback | Have | `Flags`, `Gateway` config route; console Config page | SDK client | P1 |
| 5b | Forced-update and maintenance | Have | reserved config keys `min_version`, `maintenance`, `maintenance_message`; `status` in the config reply; `test/flags.php`, `test/api.py` | show the screen | P1 |
| 6a | In-app notices | Have | `notices` route, console Notifications | SDK client | P1 |
| 6b | FCM push | Missing | none | everything | P1 |
| 7 | Transactional mail (verify, reset), suppression list, Resend and SMTP, webhook status | Have (verify and reset), Partial (templates, languages) | `TransactionalMail`, `ResendWebhook`; `test/providers.php` | custom templates | P1 |
| 8a | Licenses: redeem, check, seats, binding | Have | `Licensing.php`; `test/licenses.py` | nothing | P0 |
| 8b | Payments hook (server-key route issuing a license for an order id, idempotent) | Missing | none | manual issue in console | P1 |
| 9 | Scheduled work without cron | Missing | none | everything | P2 |
| 10a | Event counters | Have | `Meter::events` (names only, 25 per call, 40 per day) | SDK client | P1 |
| 10b | Crash reporting | Have | `crash` route, folding, daily cap, console Analytics; `test/crashes.php` | symbolication | P1 |
| 11a | AI gateway with per-app daily cap and budget | Have | `Ai.php`, `Meter` | SDK client | P1 |
| 11b | Per-user AI caps, provider failover | Missing | caps are per app only | extra server code | P1 |
| 12 | Persistent rate limits with `Retry-After` | Have | per IP, per person per app, per app; files survive restarts; `test/budget.php` (new process sees the same counters) | per-key limits beyond the app | P0 |
| 13 | Outbound webhooks | Missing | only the inbound Resend webhook exists | everything | P2 |
| 14 | Admin of end users | Have | owner `view` search over all accounts; `test/api.py` | nothing | P1 |
| 15a | Dart SDK covering accounts, documents, config, events, notices, crashes | Have | `elmahdi_cloud_auth.dart`, `elmahdi_cloud_app.dart`; `sdk/dart/test/*.dart` | nothing | P1 |
| 15b | Web SDK, console quickstart snippets | Missing | none | everything | P1 |
| 16a | Health route, backup reminder | Have | owner `health`, Overview attention; `test/owner.php` | nothing | P1 |
| 16b | Usage and disk meters | Have | `DiskUsage`; `test/disk.php` | nothing | done |
| 16c | Idempotency keys on retryable routes | Have | documents, local files, license redeem; SDK adds a key per mutation and retries with backoff; `test/idempotency.php`, `test/api.py`, `sdk/dart/test/auth.dart`. Not keyed: register (unique email), delete-account (repeatable), owner actions (project version) | nothing | P0 |
| 17 | Object-level authorization: a key or token for app A cannot read or write app B or another person's data | Have | per-app data stores, `subject` filter on documents, files and R2 objects; `test/providers.php`, `test/database.php`, `test/api.py` | nothing | P0 |
| 16d | Environment clone/export/import | Missing | none | manual | P2 |

## Plan from here (order)

1. P0: done. Idempotency, persistent rate limits and object-level authorization are P0 for apps on flaky mobile networks, and all are Have.
2. P1 done: health, conflict hint, user search, change feed, forced update, crash reports, config/events/notices client.
3. P1 left: FCM push (registry and sender), payments hook, web SDK, per-user AI caps, per-account login throttling, user data export, files above 1 MiB.
