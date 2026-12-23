# Running the services and connecting Apps

## Scope

Every client route starts with `/api/v1/projects/{project}/envs/{env}/apps/{app}`. Send `X-Project-Key` with every service request. Operations on behalf of a user also need `Authorization: Bearer <access>`. Public keys identify the App; they do not prove who the user is. The server checks the environment state, the App's scopes, the key, the service and any license conditions. A matching web origin is accepted for Web Apps only. Never send server keys from a browser. Administration uses a separate owner route with an HttpOnly session, TOTP, origin checks and the `X-Cloud-Console` header. Successful JSON requests return `ok=true`; failures return `ok=false` with a `code`. Reload the record on `stale`, and honour `Retry-After` on 429 and 503.

### Authentication

- POST to `/auth/register` or `/auth/login` with email, password and an optional device. The key needs `auth.start`. The user receives an access token valid for 15 minutes and a refresh token valid for up to 30 days. `/auth/refresh` replaces both; a retry after a lost reply keeps the person signed in (see `docs/API.md`). `me`, `profile`, `sessions`, `revoke`, `logout` and `logout-all` are available.
- Registration does not send a verification code by itself. Send the email to `request-verification` or `request-reset`, then the code to `verify`, or the code and a new password to `reset`. A code is single-use and valid for 15 minutes. Changing the password ends the account's sessions. Code requests always give the same answer, so they do not reveal whether an account exists. Check the delivery logs when a code does not arrive.
- Private accounts are stored in the App's database. Shared accounts use the environment database for authentication. The documents database changes only when data sharing is turned on explicitly. Identity and sharing mode cannot be changed after registration.

### Database

- Choose the App in the data scope picker. Define a schema such as `{"title":"string","done":"boolean"}`. Every field is required; string, number, boolean and json are supported. Make a field, for example a number, unique per owner by adding a simple field name to Unique. A collection supports at most four indexed fields, Unique included. Nested JSON cannot have custom indexes. The operation is rolled back when duplicates exist.
- Example: POST to `/database/notes` with `documents.write` and a user session.

  ```json
  {"op":"create","schema_version":1,"data":{"title":"Review","done":false}}
  ```
- With `documents.read`, use `{"op":"list","field":"done","equals":false,"limit":20}`. Pass `next` as `after` in the following request. At most 20 per page and one equality condition. A field without an index may need a scan of the user's documents in the collection. `get` takes an `id`. To edit, send `edit` with `id`, `revision` and the full `data`. To delete, send `delete` with `id` and `revision`. Maximum size 12 KiB. Putting `subject` in the body grants nothing.
- `changes` (offline sync) returns every live document from `after=0`, and deletions as tombstones; see `docs/API.md`.
- SqliteDatabase implements DatabaseAdapter. The server separates an App's users and gives server keys a write identity inside the App. The owner can inspect every row from the console. Writes run inside BEGIN IMMEDIATE. When two edits conflict on `revision`, one fails. Schema versions are kept in `collection_versions`. Changing fields needs an empty collection; indexes can change on existing data. Older databases without a history start at version 1.
- A private App uses its own SQLite database. Sharing accounts and data means the same user sees their documents in the sharing Apps of the same environment only. Programmable custom rules and cross-App joins are not supported.

### Storage

- In Apps, choose the allowed backends, then the default storage, and set read and write for each. Local needs `files.read` and `files.write` depending on the operation. R2 needs `objects.read` and `objects.write` and an active provider for the remote connection. After adding a scope, issue a key that includes it. Removing a scope from the App stops its use even with an older key.
- POST to `/app-storage` with an optional `backend` of `local` or `r2`. Without it the server decides per request. Keep `backend` and `id` together and use the same backend for later pages. There is no fallback and no automatic copy. `/storage` and `/objects` stay under the App route for a direct choice. The block also applies to Local links.
- Use multipart with the field `file` to upload, and JSON for `list`, `download` and `delete`. Supported files: JPEG, PNG, WebP, PDF and text/plain up to 1 MiB. `list` returns up to 50 rows. Local supports `folder`, `public`, and the `update` and `link` operations. Signed private links last five minutes and use `/files/{id}`. When a storage license is required, direct download is needed. Server keys for files have wider access within the storage scope, so give them only to a trusted party.
- Each App's Local limit is separate, with an extra ceiling on the database of up to 20 MiB of files until the owner turns on the storage budget (Usage and disk). New files in a shared database are attributed to the App that uploaded them; the user's ownership does not change. Older unattributed shared files stay under the shared ceiling. An App's R2 quota counts pending files too. Check `pending` after a dropped connection before deleting or uploading again. The local SQLite copy does not include R2 content. See [R2 compatibility with S3](https://developers.cloudflare.com/r2/api/s3/api/) and [SigV4 in cURL](https://curl.se/libcurl/c/CURLOPT_AWS_SIGV4.html).

### Email

- Choose Resend, SMTP or off for each App. Set the daily quota in Apps, and the per-minute limit, sender and templates in Email. There are two authentication templates and one for app messages. Use `{{code}}` in the verification and reset text only. The message template supports `{{subject}}` and `{{text}}`, and every template supports `{{project}}` and `{{app}}`. Messages are plain text only.
- Add a Resend key and a verified sender address in Providers. Connection details are stored encrypted on the server and tied to the environment and service. For SMTP, set the CodeIgniter settings in the private `.env` outside `public`: `email.protocol` = `smtp`, `email.SMTPHost`, `email.SMTPUser`, `email.SMTPPass` and `email.fromEmail`. Set `email.SMTPPort` and `email.SMTPCrypto` to 465 with ssl or 587 with tls. Check that the host allows the connection. There is no automatic switch between providers.
- POST to `/mail` with a server key holding `mail.send`, with `to`, `subject`, `text` and a unique `request_id` of 12 to 96 characters. Reuse the same id for the same request only. The server reserves the quota before sending. It keeps a limited log for 30 days with gradual clean-up. The log holds neither the message text, nor the plain address, nor the authentication code. With retries on, Resend is retried once only for HTTP 408 or 5xx with the same [Idempotency Key](https://resend.com/docs/dashboard/emails/idempotency-keys). SMTP is not retried automatically. There are no durable queues.
- Add a Resend webhook per environment at `/api/v1/projects/{project}/envs/{env}/webhooks/resend` and store its signing secret in Providers. [Resend signature verification](https://resend.com/docs/webhooks/verify-webhooks-requests) uses the raw body and the Svix headers, with a five-minute window and replay protection. The log changes only when the message id matches in this environment. This covers delivered, delivery_delayed, failed, bounced, complained and suppressed. The destination is blocked on a permanent bounce, a complaint or suppression. Unblocking from the console is not available yet. `accepted` means the provider accepted the message; SMTP does not confirm final delivery.

### Analytics

- Give the App and its key `events.write`. POST to `/events` with `{"events":["app_open","screen_view","screen_view"]}`; the two views count twice. At most 25 events per batch and 40 different names per App per day. Use generic names in lower case letters, digits and underscores. Never send email addresses, tokens or user data.
- In Analytics, choose the period and the App, then Apply. The default is seven days out of 30 available, in UTC. Event, request and cost details are limited to the selected environment. The Environments table shows the total of all Apps per environment of the same project. Open Daily to see an event per day and App. Only active days are shown.
- Requests are those reserved after the key check, including some that fail later. One request can produce several events. Route rows are not added again when AI cost is summed. The console compares estimated balances that include the reservation when billing data has not arrived. The owner report uses `POST /api/v1/owner/view` with `section=analytics` and a `report` holding `from`, `to`, `app`, `offset` and an optional `event`. Without `report` the older usage form is returned. Totals are computed before event names are paged in pages of 50 rows.
- No user or session identifiers are collected from events, so there are no daily active users or retention figures yet (planned: `docs/AUDIT/REVIEW-2026-12-23.md`, D5 to D8).
- Crash reporting: POST to `/crash` with `crash.write` (`message`, optional `stack`, `version`). Identical crashes fold into one row with a counter; they are listed in Analytics. See `docs/API.md`.

### Other services

- Remote Config and Feature Flags: GET `/config` and `/flags` with `config.read` or `flags.read`. Choose the client version with `version` (a Flutter `1.6.2+38` is accepted) and a pseudonymous installation id with `installation`. Registration sets the App and platform. The first matching rule wins. The server supports ETag. Never publish secrets or authorization decisions in values.
- Notifications are in-app messages. Read `GET /notices?after=0` with `notices.read`, ordered by id, at most 30.
- Push notifications through FCM: Apps register devices with `push.register` (`/push/register`, topics and preferences); the owner sends from Notifications, Push. See `docs/PUSH.md`.
- The AI gateway takes a POST to `/ai` with `route`, `prompt` and `ai.use`. Set the provider, model and input and output price in cents per million tokens. The daily budget is in µUSD. Routes support [OpenAI Chat Completions](https://developers.openai.com/api/reference/resources/chat/subresources/completions/methods/create) and the [Gemini compatible API](https://ai.google.dev/gemini-api/docs/openai). A public client needs an account and a license with the `ai` feature. Check the provider's billing limits; the reservation is an estimate and the bill can differ.
- See [Licenses](LICENSING.md) to choose account, device or combined mode. A license is per environment. The App choice decides where the account list comes from.

## Recovery and tests

Create backup copies every data store of the environment: the shared database and each App that keeps its data private. The last three backups of each store are kept; keep the digest shown. Pause the environment before a restore. A restore replaces one store only: local data comes back, document revisions are raised, and the session tokens in the restored database are removed. When shared accounts are separate from private data, restoring the private data does not replace the shared accounts database. A local backup holds sensitive data and must be protected. Keep a separate encrypted copy of the whole cloud folder and of the R2 files.

From the project root, run the standalone PHP suites in `test/*.php` (CI runs all of them: `.github/workflows/ci.yml`). Provider fixtures test without sending data anywhere; they do not prove real mail delivery or compatibility with a Google, OpenAI or R2 account. Run `sh tools/test-server.sh` on 8789 for a separate test environment, then `test/platform.py`, `test/storage.py`, `test/api.py` and `test/licenses.py` with Python. Wait for the rate-limit window to pass between suites. Browser tests rely on a local Chromium and Playwright in `_snapshots` and on serving dist on 8787; `node test/browser.mjs` runs them on test data after preparing sandbox/dev with platform.py (not on the owner's phone). Run `dart analyze` and the scripts in `test/` inside `sdk/dart`. Never use production data in these tests.

## Owner backup metadata

A recovery view includes `backup.digest`, the SHA-256 digest of the current SQLite snapshot for the selected scope, and `backup_sets` for every store. Restore still requires the digest, the owner password and a paused environment.
The owner overview view also returns `used` (local file bytes), `collection_count`, `published`, backup metadata for the selected scope and `backup_stores` for every store. Only recovery includes digests. Usage counters for requests, mail and AI are environment-wide UTC totals grouped by App.

## Owner usage and activity

The recovery section of `POST /api/v1/owner/view` includes `keys_active` for the selected environment. The Activity page combines that view with existing session and backup operations.

Both disk actions use the console cookie, origin and console-header checks. Supply `project` and `env` for context and audit attribution. The totals and budget cover the installation across all projects and environments.

- `POST /api/v1/owner/disk` reads a cached snapshot, measuring on the first request. Set `refresh: true` to remeasure after the 60-second cooldown. A competing measurement returns `disk_busy` (503). With `cached_only: true`, Overview gets a small summary or `{"cached":false}` without a scan.
- `POST /api/v1/owner/disk-settings` accepts integer fields `budget_mb` (1–1048576), `external_mb` (0–1048576), `warn_pct` (50–99), `crit_pct` (above warning through 100), and the current `version` (initially 0). A successful save returns updated settings and records an audit event. A version conflict returns `stale` (409). Invalid bounds return `invalid_budget` (422).

The owner supplies the budget and external allowance in MiB. Neither represents a hard limit enforced by the host. `total_bytes` adds that allowance to measured `local_bytes`. The scan covers managed storage and API logs, skips symlinks and reports R2 metadata separately in `remote`. Partition values may be unavailable and do not describe account quota. Category and project breakdowns allocate SQLite space without counting file blobs twice. Per-app table shares are estimates and shared overhead can be unattributed. The scanner checks a five-second budget between work units. A single slow SQLite call can exceed that budget. Check `partial`, `timeout`, `errors` and `measured_at` before comparing results. Only complete measurements update the UTC daily history, retained for up to 90 days. No scheduled job is required.
