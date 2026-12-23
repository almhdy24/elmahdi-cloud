# API hardening and completeness: spec for Claude Code

Scope: `api.almhdy24.com` (PHP API), its SDKs (`elmahdi-cloud-dart` and any web SDK), the docs, and the console where the API changes require it.

## Ground facts

- **Personal use, one owner. Production is live:** the Waraqatak apps (1.6.2) call the API with real users. Therefore (updated 23 Dec 2026; this replaced "breaking changes preferred", which was written before the first deploy):
  - API changes are **additive only**. Keep every public route, field and error code an installed app may use; add optional fields, new routes and new codes instead. Remove something only after no supported app version uses it, and say so in the commit.
  - When a contract changes, change **API, console types (`api.ts`), SDKs, tests and docs in the same commit**, and bump the API version constant once at the end.
  - Do not delete or wipe the owner's existing local data files. If a schema change needs a migration, write one forward-only migration (idempotent, tested on a copy of a seeded database) instead of resetting.
- The platform must be good enough that the owner's apps (all of them, present and future) **need no custom backend**. Section 3 defines what that means.
- Hosting limits from `AGENTS.md` apply: no `exec`/`shell_exec`/`proc_open`, `open_basedir`, 128M memory, 30s execution, no cron, SQLite. Lazy maintenance instead of cron.
- Device limits from `AGENTS.md` apply: no browsers, Playwright, emulators or Docker. Static checks, `php -l`, targeted tests, `npm run build`. If `npm run check` fails with `vue-tsc: not found`, run `npm ci` (dev dependencies were not installed) and retry before falling back to calling node directly. (Decision log: not run while the owner's Vite dev server is running; node is called directly.)
- Work on a new branch `api-hardening` created from the current HEAD (note: `ui-redesign` and `main` currently point at the same commit; baseline for diffs is `b15bfba`).

## 1. Finish the review that was left open

The first review was a short static pass and explicitly did not cover the following. Do all of it, and record results in `docs/REVIEW-REPORT.md` (append a section "Pass 2: API").

1. **Owner action table.** For every owner action: name, HTTP method, session required, `X-Cloud-Console` required, password re-entry required, rate limit, audit entry written, response secrets (none expected). Any mutating action without an audit entry is a finding. Any destructive action without password re-entry is a finding.
2. **Runtime route table.** Same for every app-facing route: key kind (public/server/user token), required scope, quota counter touched, idempotency support, rate limit, max body size.
3. **Types vs JSON.** Compare each TypeScript interface in `api.ts` with the actual PHP response arrays. Report and fix drift in both directions.
4. **Security headers and exposure.** Read the API's `.htaccess`/front controller for: HSTS, `X-Content-Type-Options`, `Cache-Control: no-store` on owner and token responses, CORS (exact origins for owner routes; app routes with no credentials), denial of `.env`, `.user.ini`, `*.sqlite`, `writable/`, `vendor/`, `tests/`, backups. Verify with the local PHP server and `curl -I` where possible.
5. **Add the missing defaults:** `X-Robots-Tag: noindex` on API and panel; panel `robots.txt` (`Disallow: /`); ship a `.user.ini` with `display_errors=0`, `log_errors=1` that is denied from web access, and keep the in-code forcing as well.
6. **Deep read** of what was skipped: Licensing, Objects (files), Ai, Email, backup/restore, and the Dart SDK. For each, check input validation, authorization at the object level (can key A reach app B's rows), size/time limits, error codes, and secrets in logs.
7. **Dependencies:** `composer audit` or equivalent if reachable; otherwise list the exact commands for the owner to run with network.

## 2. Best-practice hardening checklist (fix, do not just report)

Apply each item or write "not applicable" with a reason in the report.

**Auth and sessions**
- Passwords: Argon2id (or bcrypt cost >= 12 if Argon2 is unavailable), `password_needs_rehash` on login, constant-time comparisons for tokens and digests (`hash_equals`).
- User auth for apps: email verification, password reset (single-use, short-lived, hashed token), login throttling per account and per IP, generic error messages, session list and revoke, **account deletion that really deletes or anonymises the user's documents and files** (Google Play requires in-app and web deletion).
- Refresh tokens: rotation with reuse detection (reuse revokes the family). Access tokens short-lived. All token lifetimes configurable per environment.
- Owner login: TOTP replay protection, lockout with backoff persisted on disk, "remember device" bound to a server-side record that can be revoked.

**Input and output**
- Central validation layer: type, length, charset and size limits for every field; reject unknown fields on write routes; JSON depth and body size caps enforced in code.
- Unicode: normalise Arabic input where it matters (trim, NFC, strip bidi control characters from identifiers and display names, keep user text otherwise intact). Slugs and identifiers are ASCII only.
- Uniform error envelope `{ok:false, code, message_key, details?}`; every `code` documented and mapped to an Arabic message in the console; no stack traces, no SQL, no paths in any response.
- Pagination: cursor-based and stable under inserts; maximum page size; sort keys indexed.
- Time: store UTC integers; document the Khartoum offset (UTC+2, no DST) only as a display concern in clients.

**Reliability**
- Idempotency keys on every create/mutate route an app might retry (documents, files, license activation, payments hook): same key and same payload returns the stored result; same key and different payload returns `409 idempotency_mismatch`. Keys expire after 24 h; cleanup happens lazily.
- Optimistic concurrency on documents (`revision`) with a clear conflict response that includes the current revision so the client can merge.
- SQLite: WAL, `busy_timeout`, `foreign_keys=ON`, short transactions, no write under a read lock held across network calls. Test two parallel writers.
- Lazy maintenance (no cron): expired sessions, codes, idempotency keys, old audit rows, old analytics detail are pruned opportunistically (at most once per N minutes, bounded work per request).
- Rate limits per key and per IP on every public route, stored on disk/SQLite so they survive PHP restarts; `Retry-After` header on 429.
- Outbound calls (providers, mail): connect/read timeouts, bounded retries with jitter, circuit-breaker style "provider down" state surfaced in the console, never blocking a user request for more than a few seconds.

**Observability for one owner**
- Structured request log (request id, route, key id, status, duration), redacted, rotated by size. Request id returned in a header and shown in the console's activity detail.
- A single **health** route for the owner (disk, database integrity quick check, last backup age, last provider test results, PHP version/limits) feeding the Overview "needs attention" list.
- Security events (failed logins, key misuse, quota hits, refresh-token reuse) are visible in Activity with Arabic sentences.

**Data safety**
- Backup and restore: tested round trip (seed, backup, mutate, restore, compare). Restore verifies digest before replacing, takes a pre-restore safety copy, and refuses if the environment is not paused. Backups can be encrypted with an owner passphrase (optional) and downloaded.
- Integrity: `PRAGMA integrity_check` exposed in the health route (bounded in time).
- Secrets at rest: provider credentials encrypted with a key that is not stored next to the data; document where the key lives and how to rotate it.

## 3. What "no custom backend needed" means: gap analysis

Create `docs/GAP-ANALYSIS.md`. For each capability, state: **Have / Partial / Missing**, where it lives, what an app developer would still have to build on their own, and a priority (P0 = blocks launching a typical app of the owner's; P1 = commonly needed; P2 = nice to have). Then implement all P0 items and as many P1 items as the budget allows, each with tests and docs. Be honest; do not mark something Have without finding the code and a test.

Capabilities to assess (add others you find missing):

1. **Accounts:** email/password, Google sign-in, phone/OTP (if cheap), verification, password reset, account deletion, device/session management, profile document, roles/claims per app, ban/disable, anonymous-to-registered upgrade.
2. **Data:** collections, queries with filters/sort/pagination, indexes, per-user ownership rules, field validation schema, batched/transactional writes, counters, soft delete, export all of a user's data, import.
3. **Files:** upload with size/type limits, resumable or chunked upload for phones, signed download URLs with expiry, per-user and per-app quotas, image resizing/thumbnails (GD if present), orphan cleanup, R2 or local per app.
4. **Realtime/sync for offline apps:** a change feed (`since=<cursor>`), tombstones for deletes, conflict policy documented, client-supplied timestamps never trusted for ordering. (Polling is acceptable; no websockets on this host.)
5. **Config and flags:** remote config per app/environment, staged publish and rollback, forced-update and maintenance-mode flags with min supported version per platform.
6. **Notifications:** FCM push (token registry per user/device, topics, send from console and from server key, delivery log, invalid-token cleanup), in-app inbox messages.
7. **Email:** transactional templates (verification, reset, receipts), Arabic/English templates, suppression list, per-app sender, quotas, delivery status.
8. **Licensing and payments hook:** license issue/activate/validate/revoke offline-verifiable, seats and device binding, grace periods, integration point for the Elmahdi Pay manual-payment flow (a server-key route to issue a license for an order id, idempotent).
9. **Scheduled work without cron:** "run due jobs" executed lazily on requests and via a single owner-triggered or externally pinged route; supports delayed email/push, expiring licenses, daily rollups. Document the limits.
10. **Analytics and crash reporting:** event ingestion with batching and offline queue in the SDK, privacy-safe defaults, crash/error ingestion with grouping by fingerprint and a console list.
11. **AI gateway:** per-user and per-app daily caps enforced server-side, cost accounting, provider failover, prompt/response redaction in logs.
12. **Abuse protection:** per-user, per-IP and per-key rate limits, signup throttling, optional proof-of-work or token challenge for signup/reset.
13. **Webhooks (outbound and inbound):** signed, retried with backoff, replay-protected, delivery log in console.
14. **Admin of end users in the console:** server-side search of all users, view/disable/delete, force logout, see their documents/files/usage, export their data.
15. **Developer experience:** SDK for Dart and web with typed errors, automatic retries with idempotency keys, token refresh handling, offline queue, clock-skew tolerance, copy-paste quickstart per app in the console.
16. **Operations:** health, backup schedule reminder, usage and disk meters (built), cost caps, environment clone (config without data), export/import of environment settings.

### Edge cases the platform must handle (write a test or document the behaviour for each)

- Retried request after a timeout (idempotency) and double-tap submissions.
- Client clock wrong by hours (server time is authoritative; SDK sends and reads server time).
- Phone goes offline mid-upload; partial uploads cleaned lazily; resume works.
- Two devices edit the same document; stale revision rejected with merge info.
- Quota exceeded for documents, files, requests, AI, email: a clear error code per quota and the console warns before the cap.
- User deleted while a token is still alive; key revoked while requests are in flight; environment paused mid-session.
- Large lists, empty states, Arabic and mixed-direction text, emoji, very long strings, zero-width characters.
- Refresh token reuse, password reset reuse, expired verification links, email address changes.
- Backup taken during writes; restore of an older schema version.
- Provider outage (mail/R2/AI): fail fast with a retryable code; console shows provider health.
- Disk nearly full: writes degrade gracefully with a specific code; the Usage page rule alerts the owner.
- PHP time limit hit mid-operation: operations are resumable or atomic.

## 4. Console: finish and polish

- Fix every P2 from the first review (messages, sparkline, noindex).
- Re-verify `docs/UI-REDESIGN.md` phases against the code: for each acceptance line, find the code that satisfies it. Implement what is missing.
- New console surfaces required by section 3: user admin with server-side search, health panel, provider health, push and crash pages if implemented, SDK quickstart snippets. Follow the existing design tokens and dialog rules.
- Mobile first: check the CSS for 360px by reading it; no horizontal overflow, 44px targets, `dvh` sheets.
- No emoji icons, Arabic UI strings, English code and comments.

## 5. Order of work and commits

1. Section 1 then fix P0/P1 findings. Commit per fix.
2. Section 2 hardening items, grouped by area, one commit per group. Tests with each.
3. Section 3: write `docs/GAP-ANALYSIS.md` first and commit it. Implement P0 items, then P1 by value. One commit per capability.
4. Section 4 console work, kept in step with API changes.
5. Rebuild release zips, regenerate `SHA256SUMS`, `php -l` on everything, all PHP tests, `npm ci && npm run check && npm run build`, compare `dist/` with the panel zip.
6. Update `docs/HANDOFF.md` and `docs/REVIEW-REPORT.md`.

If budget runs short, stop after finishing a commit and list in `docs/HANDOFF.md` exactly what remains, ordered by priority.

## 6. Definition of done

- Every item in Sections 1 and 2 is fixed or documented as not applicable with a reason.
- `docs/GAP-ANALYSIS.md` exists, is honest, and every P0 row is Have.
- All tests pass; `npm run check` and `npm run build` pass; release zips rebuilt and checksums verified; no secrets, SQLite files or tests in release zips.
- Docs match the code: README, API.md, VERIFICATION.md list the real routes, error codes and limits.
- A list of owner manual checks for the real host and a real browser is in `docs/HANDOFF.md`.
- Double check the Double check was applied to every claim marked verified (two independent methods recorded).
