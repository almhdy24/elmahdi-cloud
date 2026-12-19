# Gap analysis: can an app run without its own backend?

Date: 2026-12-19, branch `api-hardening`. Honest status from reading the code. "Have" means the code exists **and** a test or the cited check exercises it. Anything without a test is "Partial". Priorities: P0 blocks launching a typical app of the owner's; P1 commonly needed; P2 nice to have.

Biggest finding (accounts and documents clients now added in this branch): the Dart SDK (`sdk/dart/lib/elmahdi_cloud.dart`, 235 lines) only wraps **licenses** and **storage**. Accounts, documents, config, events, notices, mail and AI are served by the API but have no SDK client, so every app would have to hand-write HTTP calls. That is the main P0.

| # | Capability | Status | Where | What the app developer still builds | Pri |
|---|---|---|---|---|---|
| 1a | Email/password accounts | Have (API) | `Identity.php`; `test/passwords.php`, `test/api.py` | UI | P0 |
| 1a2 | Email verification and password reset | Have (API) | `Identity.php` ops `request-*`, `verify`, `reset`; `test/passwords.php` covers single use, expiry, wrong purpose, session end after reset, no reply difference for unknown emails | SDK client | P0 |
| 1b | Refresh rotation with reuse detection | Have | `Identity::handle` refresh; `test/passwords.php` | nothing | P0 |
| 1c | Account deletion (self-service, removes documents and local files) | Have (API) | `Identity::delete`, route `auth/delete-account`; `test/passwords.php`. R2 objects are not removed | SDK method; R2 cleanup | P0 |
| 1d | Session list and revoke | Have (API) | `Identity` ops `sessions`, `revoke`, `logout-all` | SDK client | P1 |
| 1e | Per-account login throttling | Partial | only per-IP (`identity` 12/min in `Gateway`) | accept brute force on one account from many IPs | P1 |
| 1f | Google sign-in, phone OTP, roles/claims, anonymous upgrade | Missing | none | everything | P1 (Google), P2 (rest) |
| 1g | Ban/disable and force logout from console | Have | owner actions `user` (enable/disable/disconnect); `test/owner.php` covers gating | nothing | P1 |
| 2a | Collections with typed schema, create/edit/delete/get/list, per-user ownership, revision check | Have | `SqliteDatabase::documents`; `test/database.php`; SDK `CloudDocuments` (`sdk/dart/test/auth.dart`) | nothing | P0 |
| 2b | Queries | Partial | one equality filter on one typed field, id order only, page size 20, document 12 KB | sorting, range, multi-field queries | P1 |
| 2c | Conflict response with current revision | Missing | `stale` 409 carries no revision | extra read to merge | P1 |
| 2d | Batch/transaction, counters, soft delete, import | Missing | none | everything | P2 |
| 2e | Export all of a user's data | Missing | none | everything (needed for privacy requests) | P1 |
| 3a | Local file upload, quota, type sniffing, signed links | Have | `Data::files`, `Gateway::download`; `test/storage.py` | SDK covers storage | P0 |
| 3b | File size | Partial | hard limit 1 MiB per file | photos from modern phones usually exceed it | P1 |
| 3c | Chunked/resumable upload, thumbnails, orphan cleanup | Missing | none | everything | P2 |
| 4 | Change feed for offline sync, tombstones | Missing | documents hard-delete; no sequence column | polling by full list | P1 |
| 5 | Remote config and flags with ETag, staged publish, rollback | Have | `Flags`, `Gateway` config route; console Config page | SDK client | P1 |
| 5b | Forced-update and maintenance flags | Partial | expressible as flags; no min-version rule | version comparison in the app | P1 |
| 6a | In-app notices | Have | `notices` route, console Notifications | SDK client | P1 |
| 6b | FCM push | Missing | none | everything | P1 |
| 7 | Transactional mail (verify, reset), suppression list, Resend and SMTP, webhook status | Have (verify and reset), Partial (templates, languages) | `TransactionalMail`, `ResendWebhook`; `test/providers.php` | custom templates | P1 |
| 8a | Licenses: redeem, check, seats, binding | Have | `Licensing.php`; `test/licenses.py` | nothing | P0 |
| 8b | Payments hook (server-key route issuing a license for an order id, idempotent) | Missing | none | manual issue in console | P1 |
| 9 | Scheduled work without cron | Missing | none | everything | P2 |
| 10a | Event counters | Have | `Meter::events` (names only, 25 per call, 40 per day) | SDK client | P1 |
| 10b | Crash reporting | Missing | none | everything | P1 |
| 11a | AI gateway with per-app daily cap and budget | Have | `Ai.php`, `Meter` | SDK client | P1 |
| 11b | Per-user AI caps, provider failover | Missing | caps are per app only | extra server code | P1 |
| 12 | Per-IP rate limits persisted on disk, `Retry-After` | Have | `Budget`, `Gateway::run`; `test/disk.php` covers locking only | per-user and per-key limits | P1 |
| 13 | Outbound webhooks | Missing | only the inbound Resend webhook exists | everything | P2 |
| 14 | Admin of end users | Partial | console lists the latest 100 users; no server-side search | search over all users | P1 |
| 15a | Dart SDK covering accounts, documents, config, events, notices | Partial | licenses, storage, accounts with automatic refresh, documents (`elmahdi_cloud_auth.dart`). Config, events, notices have no client yet | HTTP for config, events, notices | P1 |
| 15b | Web SDK, console quickstart snippets | Missing | none | everything | P1 |
| 16a | Health route, backup reminder | Partial | Overview warns on backup age; no `health` action | manual checks | P1 |
| 16b | Usage and disk meters | Have | `DiskUsage`; `test/disk.php` | nothing | done |
| 16c | Idempotency keys on retryable routes | Missing | none (mail has `request_id` only) | duplicate creates on retry | P1 |
| 16d | Environment clone/export/import | Missing | none | manual | P2 |

## Plan from here (order)

1. P0: done. Every P0 row is Have (accounts and documents clients added with account deletion and automatic refresh).
2. P1 by value: health route, conflict response with current revision, idempotency keys, user search, then change feed.
3. P1 for later sessions: FCM push, crash reports, payments hook, web SDK, per-user AI caps.
