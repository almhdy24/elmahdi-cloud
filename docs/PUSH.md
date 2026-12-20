# Push notifications (Firebase Cloud Messaging)

Personal-use design: one owner, a few apps, one Firebase project per environment. Nothing here is deployed. The API never contacts Google in tests; the provider is faked behind `ProviderHttp`.

## What it does

An app gives the platform its FCM registration token. The owner composes a message in the console (Notifications, Push) and picks an audience. The API reads the matching tokens from its own database and sends one FCM HTTP v1 request per token. Topics are labels kept by this platform per installation; **no FCM topic is ever created**, so unsubscribing is immediate and there is nothing to clean up at Google.

## Setup (once per environment)

1. Firebase console, your project, Project settings, Service accounts, "Generate new private key". This downloads a JSON file with `"type": "service_account"`. Keep it private.
2. The Firebase Cloud Messaging API (V1) must be enabled for the project (Google Cloud console, APIs and services). The service account needs the role **Firebase Cloud Messaging API Admin** (or the broader "Firebase Admin SDK Administrator Service Agent", which the default key already has).
3. Console, Providers, Firebase Cloud Messaging, "Set up": paste or upload the JSON, keep Enabled on, enter the owner password. The file is validated in the browser and again on the server (type, project id, service-account email, RSA key of 2048 bits or more), then only four fields are kept and **sealed with AES-256-GCM** like every other provider secret. It is never shown again. The console shows only the project id and the service-account email.
4. Press "Test" next to the provider. The API gets an OAuth token and asks FCM to **validate** (not deliver) a message to a topic. `fcm_denied` means the API is not enabled or the role is missing; `fcm_auth` means the key was revoked or the server clock is wrong by more than a few minutes.
5. In Apps, edit the app and turn on the scope **`push.register`**, then issue a new public key (an existing key keeps the scopes it was issued with). Server keys can never hold this scope.
6. In the Flutter app: add `firebase_messaging`, get the token, hand it to `CloudPush.register` (see `sdk/dart/README.md`). The app needs the Firebase configuration files (`google-services.json`, `GoogleService-Info.plist`) of the **same** Firebase project.

## Scope and keys

`push.register` is a public-key scope. Every push route also needs `X-Installation-Key` (64 hex characters, the same per-install value used for licenses). The platform stores an HMAC of it, never the key. An optional `Authorization: Bearer <account token>` links the token to the signed-in account (needs the Authentication service); without it the link is cleared on the next register.

## App routes

All `POST`, under `/api/v1/projects/{project}/envs/{env}/apps/{app}/push/`, JSON, at most 16 KiB. Optional `Idempotency-Key`.

| Route | Body | Result |
|---|---|---|
| `register` | `token` (A-Z a-z 0-9 `_ : . -`, 20 to 4096 bytes), `platform` (`android ios web macos`), `app_version` (dotted number, optional `+build`), `locale` (optional, like `ar-SD`), `topics` (optional list) | `{registered, enabled, tokens, topics}` |
| `unregister` | `token` (optional: only that token; without it every token of this installation and its topics) | `{removed}` |
| `topics` | `subscribe` and/or `unsubscribe`, lists of topic names | `{topics}` |
| `preferences` | `enabled` (bool). `false` is the opt-out: nothing is sent to any token of this installation | `{enabled}` |

Rules: register is an upsert per token (repeat it on every app start and on `onTokenRefresh`). A token seen under another installation (reinstall, restored phone) **moves** there, and the old installation loses it. At most **3 tokens per installation**: a fourth evicts the least recently seen. Opt-out survives token refresh (a new token inherits it). Topic names: lowercase, `[a-z][a-z0-9_-]{1,39}`, at most **20 per installation** (`topic_limit`), and anything that looks like an address, a phone number or an id (6 or more digits in a row, 24 or more hex characters, `@`) is refused. **Never put personal data in a topic**; a topic is a public label shared by many devices (`news`, `beta-testers`, `offers-sd`). At most **5000 devices per app** (`device_limit` 409). Limits per IP (60 a minute) and per installation (30 a minute).

## Owner actions (console session, `X-Cloud-Console: 1`)

Same envelope as other owner actions. Mutations carry the project `version` (`409 stale` otherwise).

| Action | Needs | Notes |
|---|---|---|
| `push-send` | version, `Idempotency-Key` (real sends) | `app`, `audience`, `title`, `body`, optional `data`, `link`, `ttl`, `priority`. `dry_run: true` returns `{audience, installations, opted_out, allowed, limits}` and changes nothing (no key, no version). A real send bumps the version, writes the audit row `push-send` and sends the first chunk. To continue: `{message, continue: true}`; to stop: `{message, cancel: true}` (audit `push-continue`, `push-cancel`; the version must be current but is not bumped) |
| `push-list` | none | `app` (optional), `limit` 1 to 50, `before` (the `next_before` of the previous page). Each message: audience, counts `total targeted accepted failed removed`, `state` (`sending done failed cancelled`), `error` |
| `push-devices` | none | `app`, `search` (account id, installation id prefix, exact version, exact topic), `platform`, `limit`, `offset`. Counts per platform, opted out, installations, top topics, and a page of devices (the token is shown as its last 6 characters only) |
| `push-purge` | version, owner password, `Idempotency-Key` | `app`, `what`: `stale` (not seen for `days`, default 270, 30 to 3650), `opted_out`, `all`, `history` (messages older than `days`, default 90, 7 to 3650) |
| `push-test` | none | Validates the stored service account, see Setup 4 |

### Audiences

`{type:'all'}`, `{type:'topic',topic}`, `{type:'platform',platform}`, `{type:'version',min?,max?,platform?}` (inclusive, at least one end; a device that never reported a version is outside every range), `{type:'account',account}` (user id from Authentication), `{type:'installation',installation}` (the 64-hex installation id shown in Devices). Opted-out devices are never in the audience. The audience is fixed when the send starts.

### Message limits (UTF-8 bytes, so Arabic costs two bytes a letter)

| Field | Limit |
|---|---|
| `title` | 160 bytes (80 Arabic letters), no line breaks |
| `body` | 1200 bytes (600 Arabic letters), line breaks allowed |
| `data` | at most 20 keys, key `[A-Za-z][A-Za-z0-9_.-]` up to 40 characters, string values, 1800 bytes for all keys and values together. Reserved: `from`, `message_type`, `notification`, `link`, and keys starting with `google` or `gcm` |
| `link` | up to 400 bytes, `scheme://...` (opened by your app; sent as `data.link`, and as the web click target when it is `https://`) |
| `ttl` | 60 to 2419200 seconds (28 days), default 86400 |
| `priority` | `normal` (default) or `high` |

The JSON is sent unescaped, so Arabic is 2 bytes a letter on the wire and the whole FCM message stays well under its 4096 byte limit.

## Sending within 30 seconds

The host allows 30 s a request, so a send is a series of calls, each at most 200 tokens:

1. The first call (`push-send`) creates the message row (`state: sending`, a cursor `resume_id`, the audience `total`) and sends the first chunk.
2. A chunk sends 50 requests at a time in parallel (`curl_multi`). It stops starting new rounds after **18 s**, and no round or retry starts after **22 s**; a round has a 2 to 10 s timeout, so a call ends before 25 s.
3. The reply has `more: true` while devices remain. The console shows a **Continue** step; pressing it sends `{message, continue: true}` and picks up exactly after the last device handled.
4. A call takes a 35 s lease on the message, so two Continues cannot overlap (`in_progress` 409). If a call dies mid-way, the lease expires and Continue repeats at most one round of 50.

**Maximum audience per send: 5000 devices (`audience_too_large`)**, which is also the device cap per app. At 200 tokens per call that is 25 calls at most; normally FCM answers in 100 to 300 ms and a call handles all 200. Daily caps per app (UTC day): **50 messages** and **20000 tokens contacted** (`daily_limit` 429 with `retry_after`, counted in `usage_daily`, metric `push`).

## What FCM answers and what we do

| FCM | Meaning | Action |
|---|---|---|
| 200 | accepted | `accepted` +1 |
| 404 `UNREGISTERED`, 403 `SENDER_ID_MISMATCH`, 400 `INVALID_ARGUMENT` naming the registration token | the token is stale or belongs to another Firebase project | the device row is **deleted**, `removed` +1 |
| 400 `INVALID_ARGUMENT` about the payload | our message is wrong | the send stops as `failed`, error `fcm_rejected`; no token is deleted |
| 401 | access token expired or revoked | renewed once and the round repeated; still 401: `failed`, `fcm_auth` |
| 403 other (`PERMISSION_DENIED`) | API not enabled or role missing | `failed`, `fcm_denied` |
| 429, 500, 502, 503, 504, no answer | transient | up to 2 retries; waits `Retry-After` (at most 8 s, never past the deadline), else 1 s then 2 s; then counted `failed` |

Provider text is never stored or logged. The history keeps only the counts and a short error code.

### What happens when a token goes stale

Tokens go stale when the app is uninstalled, data is cleared, or the device is unused for about 270 days. The next send that reaches that token gets `UNREGISTERED` and the platform deletes the row; the installation's other tokens stay. The app registers its current token on every start, so a healthy device comes back by itself. Rows never reached (the app is opted out, or never in an audience) are removed by `push-purge` with `what: stale`.

## OAuth token cache

The RS256 JWT (header `alg RS256, typ JWT, kid`; claims `iss` = service-account email, `scope` = `https://www.googleapis.com/auth/firebase.messaging`, `aud` = `https://oauth2.googleapis.com/token`, `iat`, `exp` = `iat` + 3600) is built with `openssl_sign` and exchanged for an access token. The token is kept **sealed** in `push_tokens_cache` (control database, not a file) until 120 s before it expires, and is discarded when the credential changes. Two requests refreshing at once are harmless.

## Data

Control database, created lazily on SQLite and in `control-mysql.sql` on MySQL/MariaDB (same column order; re-import it once, it is additive):

| Table | Holds |
|---|---|
| `push_devices` | one row per token: HMAC installation id, `token_hash` (sha256, the lookup key), the token (TEXT), platform, app version (and a sortable `vkey`), locale, account id, `enabled`, `created`, `seen` |
| `push_topics` | `(pid, app, topic, installation)` |
| `push_messages` | sent messages: audience, text, data, counters, cursor, lease, state; deleted after 90 days |
| `push_tokens_cache` | one sealed OAuth access token per environment |

The audit log gets `push-send`, `push-continue`, `push-cancel`, `push-purge` rows (action names only, never message text).

## Error codes

`invalid_token`, `invalid_platform`, `invalid_locale`, `invalid_version`, `invalid_topic`, `topic_limit`, `not_registered` 404, `device_limit` 409, `installation_required`, `invalid_audience`, `invalid_push`, `invalid_push_data`, `invalid_push_link`, `empty_audience`, `audience_too_large`, `push_not_found` 404, `push_finished` 409, `in_progress` 409, `daily_limit` 429, `idempotency_required` 400, `connector_disabled` 503, `invalid_secret` (service-account file), `fcm_auth`, `fcm_denied`, `fcm_rejected`, `fcm_unreachable` (all 502; also stored as a message `error`). The console maps each to a sentence in `messages.ts`.

## Limits worth knowing

- A public key can register tokens, so anyone who extracts the key from the app can fill the 5000 device slots with made-up tokens (60 registrations a minute per IP, 30 per installation key). Firebase rejects made-up tokens on the first send and they are removed then, or with `push-purge`. For one owner and a few apps this is accepted; the rate limits make it slow.
- Delivery is not confirmed: FCM `accepted` means Google took the message. There is no per-device delivery report, and no scheduled or recurring sends.
- Tokens are stored in the clear in the control database (they are identifiers, not credentials). Anyone with the database can see them but cannot send with them: sending needs the sealed service account.
- Two owners sending at once to the same app each get their own message; only one call may run per message at a time.

## Not verified

No real FCM or Google OAuth round trip was possible (no credentials, no network by rule). What is covered: the JWT is verified against the public key in the tests, requests and answers follow the FCM HTTP v1 documentation, and the parallel transport was run against a loopback server. The first real send in a Test environment should be a one-device audience. The `push-test` validate-only call to a topic is expected to answer 200; if Google rejects that shape for your project, the other checks (OAuth) still prove the key.
