# Feedback and bug reports

Personal-use design: one owner, a few apps. An app sends a bug report, idea or question; the owner reads it in the console (Engage, Feedback), changes its status, writes an internal note and may reply. The sender sees the status and the owner's public replies for their own installation or account only.

## Setup

1. Console, Apps, edit the app, turn on the scope **`feedback.write`**, then issue a new public key (an existing key keeps the scopes it was issued with). Server keys can never hold this scope.
2. In the app: `CloudFeedback` (see `sdk/dart/README.md`) or the routes below.
3. Optional: to e-mail the owner's replies, the app needs the scope `mail.send` and a working Email provider (Email page). Without them a reply is only shown in the app.

## App routes

Under `/api/v1/projects/{project}/envs/{env}/apps/{app}/feedback/`. Public key (`X-Project-Key`) and the installation key (`X-Installation-Key`, 64 hex characters, the same value as for push and licenses) are required. The platform stores an HMAC of the installation key, never the key. An optional `Authorization: Bearer <account token>` links the ticket to the signed-in account (needs the Authentication service), so the person can read it from another device.

| Route | Method | Body | Result |
|---|---|---|---|
| `send` | POST JSON, or `multipart/form-data` with the same fields plus up to 3 files (`files[]`) | `kind` (`bug idea question other`, default `other`), `message`, `contact`, `app_version`, `platform`, `locale`, `extra` | `{id, kind, status, created, attachments, duplicate}` |
| `attach` | POST `multipart/form-data` | `ticket` plus `file` or `files[]` | `{id, attachments}` |
| `mine` | GET (or POST) | query `limit` (1 to 20), `before` (the `next` of the previous page) | `{tickets:[{id, kind, status, created, updated, message, replies:[{n, created, body}], attachments:[{id, name, mime, bytes}]}], next}` |

`send` and `attach` accept an `Idempotency-Key`: a retry returns the stored answer.

### Limits and rules (UTF-8 bytes, so Arabic costs two bytes a letter)

| Field | Rule |
|---|---|
| `message` | required, at most **4000 bytes** (2000 Arabic letters), valid UTF-8, kept exactly as sent (nothing is trimmed or stripped). Tab and line breaks are allowed. Other control characters (including C1 controls and NUL) are **refused**, not removed. A message with only blanks is refused |
| `contact` | optional e-mail address, at most 254 bytes |
| `app_version` | optional, `[A-Za-z0-9][A-Za-z0-9._+-]`, up to 32 characters |
| `platform` | optional: `android ios web macos windows linux server other` |
| `locale` | optional, like `ar-SD` |
| `extra` | optional object, at most **10 keys** (`[A-Za-z][A-Za-z0-9_.-]`, up to 40 characters), string values without control characters, **500 bytes** for all keys and values together. In multipart a JSON text |
| attachments | at most **3 per ticket**, each at most **1 MiB**, content type decided by the server from the bytes: `image/png`, `image/jpeg`, `image/webp`, `text/plain` (valid UTF-8), `application/pdf`. SVG, HTML, GIF and everything else give `unsupported_type`. The file name (up to 140 characters, no `/`, `\` or control characters) is kept as given and never used as a path |
| unknown fields | refused (`invalid_input`) |

Abuse limits: **10 tickets per installation per day**, **200 per app per day** (`feedback_limit` 429), 10 sends or attaches per IP per minute and 20 calls per installation per minute (`too_many` 429 with `Retry-After`). **Duplicates**: the same installation sending the same message again within 10 minutes gets the same ticket back (`duplicate: true`) and creates nothing (files sent with the duplicate are not stored; use `attach`). A ticket the owner marked as spam is shown to the sender as `new`.

Attachments are private blobs in the app's own data store (`files` table, subject `fb:<ticket>`, folder `_feedback`): they are counted by the project quota, the app's local storage pool (`quota` 409 when full) and the Usage page (category Files). They are never public and have no public link; the sender cannot download them again.

### Errors

`installation_required` (422), `invalid_feedback`, `message_too_long`, `invalid_contact`, `invalid_version`, `invalid_platform`, `invalid_locale`, `invalid_extra`, `invalid_input` (422), `invalid_attachment` (422), `unsupported_type` (415), `too_large` (413), `attachment_limit` (409), `upload_failed` (422), `feedback_not_found` (404), `feedback_limit` (429), `quota` (409), `denied` (403: wrong key kind or scope), `disabled` (403: environment paused), `project_trashed` (410), `schema_outdated` (409: MySQL tables missing).

## Owner actions (console session, `X-Cloud-Console: 1`)

POST `/api/v1/owner/<action>` with `project` and `env`. None needs the project `version` and none changes it; the audit log gets only the action name (`feedback-update`, `feedback-reply`, `feedback-delete`), never message text, contact or ids.

| Action | Body | Notes |
|---|---|---|
| `feedback-list` | `app`, `status` (`new open resolved spam`; without it everything except spam), `kind`, `search` (message, contact, labels, note or ticket id; case-insensitive; wildcards are literal), `unread` (true), `limit` (1 to 50), `offset` | `{tickets, more, counts:{new,open,resolved,spam,unread}, limits}` |
| `feedback-get` | `id` | Full ticket with replies and attachments, and marks it read. Each attachment has `path` and `query`: the link is `…/api/v1/projects/{project}/envs/{env}/{path}{query}`, signed (HMAC) and valid for **5 minutes** |
| `feedback-update` | `id` and at least one of `status`, `labels` (at most 10, `[a-z0-9][a-z0-9_-]` up to 24), `note` (internal, at most 2000 bytes), `unread` | |
| `feedback-reply` | `id`, `body` (at most **2000 bytes**), `notify` (default true) | The reply is public (visible in `mine`) and moves `new` to `open`. Mail is sent only when the ticket has a `contact`, the app has the scope `mail.send` and its Email provider is not `off`; otherwise `mail: "skipped"`. A mail failure never undoes the reply (`mail` holds the error code). Accepts an `Idempotency-Key` |
| `feedback-delete` | `id`, owner `password` | Hard delete of the ticket, its replies and its files. Repeating it answers `deleted: false` |
| `feedback-export` | same filters as list | `{export:{format:"elmahdi-feedback", version:1, tickets:[…]}, more}`: one page as JSON, without file bytes |

The signed link route is `GET /api/v1/projects/{project}/envs/{env}/feedback-files/{file}/{app}?expires=…&sig=…`. It answers `404 not_found` for a wrong signature, a different app, an expired or altered `expires`, and serves the file as an attachment with `Content-Security-Policy: default-src 'none'; sandbox` and `nosniff`.

## Restore, trash and account deletion

* Tickets live in the console database, files in the app's data store. After an environment restore the console reconciles both: a file that is no longer listed is erased, a listed file the snapshot lacks is dropped from the ticket.
* Deleting an account unlinks its tickets (they stay for the owner) and removes nothing else.
* A trashed environment answers `410 project_trashed` on every feedback route; permanent delete removes its tickets.

## Privacy

A ticket holds what the person typed, and maybe their e-mail. Do not log it. The console shows the address only to the owner; the audit log and the server logs carry no ticket text. Tell your users what you collect.

## MySQL / MariaDB

`feedback_tickets`, `feedback_replies`, `feedback_files` are in `api.almhdy24.com/app/Cloud/control-mysql.sql` (additive, `CREATE TABLE IF NOT EXISTS`; import the file again, nothing existing is altered). SQLite creates them on first use.
