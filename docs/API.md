# API reference (current behaviour)

Base: `https://api.almhdy24.com`. Nothing is deployed yet; contracts may still change. Times are UTC epoch seconds; Khartoum (UTC+2, no DST) is a display concern for clients.

## Envelope

Success: `{"ok":true, ...}`. Failure: `{"ok":false,"code":"<code>","message_key":"<code>","details":{...}}` (`details` only when the server has safe context, for example a stale edit returns the stored `revision` and `current` data). HTTP status follows the code. 429, 503 carry `Retry-After`. The console maps every code to Arabic in `panel.almhdy24.com/src/messages.ts`. No stack traces, SQL or paths are returned; unexpected errors become `unavailable` 503.

## App routes

All under `/api/v1/projects/{project}/envs/{env}/apps/{app}`, key in `X-Project-Key`, user token in `Authorization: Bearer`.

| Route | Methods | Scope | Notes |
|---|---|---|---|
| `config`, `flags`, `notices` | GET | `config.read`, `flags.read`, `notices.read` | ETag and `If-None-Match` for config and flags |
| `database/{collection}` | GET, POST | `documents.read` / `documents.write` | ops `create edit delete list get`; page size 1 to 20; document at most 12288 bytes; edit and delete need `revision`; `stale` 409 returns `details.revision` and `details.current` |
| `auth/{op}` | POST | `auth.start` | ops: `register login refresh logout logout-all me profile sessions revoke request-verification verify request-reset reset delete-account`; 12 requests per minute per IP |
| `licenses/redeem`, `licenses/check` | POST | `licenses.use` | public key only |
| `app-storage`, `storage`, `objects` | POST | `files.*`, `objects.*` | local files at most 1 MiB, types jpeg, png, webp, pdf, plain text |
| `files/{id}` | GET | none, signed or public | signed links last 5 minutes |
| `events` | POST | `events.write` | up to 25 names per call, 40 distinct per day |
| `mail` | POST | `mail.send` | server keys only |
| `ai` | POST | `ai.use` | 10 per minute per IP, per-app daily request and budget caps |

JSON bodies must be `application/json`, at most 96 KiB, depth 32. Each app has a daily request cap (`daily_limit` 429). A 429 `too_many` is the per-IP limit stored on disk.

### Accounts

- Passwords: Argon2id when PHP has it, otherwise bcrypt cost 12; rehashed on login when needed. Minimum 10 characters.
- `refresh` rotates the token. Presenting an already used refresh token after more than 30 seconds revokes all sessions of that account (`refresh_reuse` 401); within 30 seconds it is a plain 401 so a lost reply can be retried by signing in.
- `delete-account` needs the password. It deletes the account, tokens, documents and local files of that person. Objects in R2 are not removed.

## Owner routes

`POST /api/v1/owner/{action}` with header `X-Cloud-Console: 1`, the panel origin and the session cookie. Every action except `login` needs a session. Password re-entry is required for: `issue rotate restore license license-policy application ai-route connector email-settings` and for `file` with `op=delete`. Owner events (`owner-login`, `owner-login-failed`, `owner-logout`, `owner-logout-all`, `owner-disconnect-session`) are audited with no project and shown in Activity for 90 days.

Backups: the last three are kept (`<id>.backup`, `.2.backup`, `.3.backup`). Creating a fourth drops the oldest and the reply says `dropped:true`. Restore accepts the digest of any kept backup, needs a paused environment and the password, and first saves the live data as `<id>.prerestore.backup` (one slot).

## Hosting files

`public/.user.ini` sets `display_errors=0` and `log_errors=1` and is denied by `public/.htaccess`, as are `.env*`, `*.sqlite*`, `*.backup`, `*.log`, `*.sql`. Headers: `X-Robots-Tag: noindex`, `nosniff`, HSTS, and `Cache-Control: no-store` on API responses.
