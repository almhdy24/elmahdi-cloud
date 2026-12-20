# App data backups (per-user cloud backup)

A signed-in person can keep a backup of their app's own data (settings, progress, a sync snapshot) in the cloud and restore it on another phone. This is **not** the owner's environment backup (Activity, Backups); it belongs to one account of one app.

## Encrypt on the device

The server stores **opaque bytes**. It never opens, parses, scans or decrypts them, and cannot. Clients should encrypt before upload (for example AES-GCM with a key derived from the person's passphrase, or kept in the platform keystore) and keep that key outside the platform. Anything not encrypted is readable by whoever can read the owner's storage. The SDK sends and verifies a SHA-256 checksum of the bytes it is given; it does not encrypt for you.

## Setup

1. Console, Apps, edit the app, turn on the scope **`backup.use`** (needs the Authentication service), then issue a new public key. Server keys can never hold it.
2. Console, Build, **App data backups**: pick the app and set the limits (below). A new app uses the defaults.
3. In the app: `CloudBackup` (see `sdk/dart/README.md`), signed in with `CloudAuth`.

## App routes

Under `/api/v1/projects/{project}/envs/{env}/apps/{app}/backup/`. Public key plus `Authorization: Bearer <account token>` (every backup belongs to one account: `401 unauthorized` without it). `put` and `delete` accept an `Idempotency-Key`.

| Route | Method | Body | Result |
|---|---|---|---|
| `put` | POST JSON, or `multipart/form-data` (`file` instead of `payload`) | `name` (default `default`), `label`, `checksum` (SHA-256, 64 lower-case hex), `payload` (standard base64), `expected_version` | `{backup:{name,version,label,bytes,checksum,created}, kept}` |
| `list` | GET or POST | `name` (optional) | `{backups:[…newest first], limits:{enabled,max_bytes,versions,user_quota,used}}` |
| `get` | GET or POST | `name`, `version` (default: the newest) | `{backup:{…, payload}}` (base64) |
| `delete` | POST | `name`, `version` (default: every version of the name) | `{removed}` |

* `name`: `[A-Za-z0-9][A-Za-z0-9_.-]`, up to 64 characters, at most **20 names** per account (`backup_names` 409). `label`: free text up to 64 characters (a version label such as the app version); no control characters.
* `payload` must be canonical base64 (padding included, no spaces). Raw size 1 byte up to the app's limit, **never more than 5 MiB** (`backup_too_large` 413; checked before decoding). The checksum is verified against the decoded bytes (`backup_checksum` 422).
* **Versions.** Every `put` makes version `n+1` of that name (a counter per account and name). Only the newest *N* versions are kept (default 3, owner setting 1 to 10); the older ones are erased after the new one is committed. Lowering N trims on the next put.
* **Concurrency (`expected_version`).** Give the version you last read (`0` means "must not exist yet"). If the newest version is another number the put is refused with `409 version_conflict` and `details.current_version`; nothing is written. Without it the put always succeeds (last writer wins).
* **Quotas, exact.** A put that makes the account total *equal* to its quota is accepted, one byte more gives `backup_user_quota` (409). Same for the app total (`backup_app_quota`). Versions that this put rotates out are subtracted first, so replacing a backup at the limit works. The app's local storage pool (`local_mb`, shared with files and feedback attachments) is a third ceiling: `quota` (409).
* **Safe failure.** The bytes are stored first and the entry is committed after; if anything fails the new bytes are removed and the previous versions are untouched. A crash between the two leaves an unlisted blob that the next restore reconcile or owner purge erases.
* **Integrity.** `get` re-hashes the stored bytes and answers `500 backup_corrupt` rather than return bytes that no longer match.
* Disabling the service (owner switch) refuses new puts (`backup_disabled` 403); people can still list, download and delete.
* Rate limits: 10 writes a minute per account, 30 writes a minute per IP, 90 reads a minute per IP.

Errors: `invalid_backup` (422), `backup_checksum` (422), `backup_too_large` (413), `version_conflict` (409), `backup_user_quota`, `backup_app_quota`, `backup_names`, `quota` (409), `backup_not_found` (404), `backup_disabled` (403), `backup_corrupt` (500), `unauthorized` (401), `denied`, `disabled`, `auth_required` (403), `project_trashed` (410), `schema_outdated` (409).

## Where the bytes live, and disk usage

Metadata (account, name, version, label, size, checksum) is in the console database. The bytes are private rows in the app's own data store (`files` table, subject `bk:<account>`, folder `_backups`), so the project quota, the app's local pool and the Usage page (category Files) include them. They are never public and never signed-link downloadable. (The Usage page's Backups category means the owner's environment backups and is unchanged.)

## Account deletion and restore

* `auth/delete-account` removes the person's backups (bytes and entries) in the app and in every app that shares the account.
* Owner restore of an environment: entries live in the console database, so a restore **cannot resurrect a deleted backup**. After the swap the console erases bytes it no longer lists and drops entries whose bytes the snapshot lacks.
* A trashed environment answers `410 project_trashed`; permanent delete removes everything.

## Owner actions

| Action | Body | Notes |
|---|---|---|
| `backup-settings` | `app`, `version`, `enabled`, `max_bytes` (1024 to 5242880), `versions` (1 to 10), `user_quota`, `app_quota` (1024 to 1073741824; `max_bytes` <= `user_quota` <= `app_quota`) | Bumps the project version, audit `backup-settings` |
| `backup-stats` | `app` | settings, defaults, totals (backups, accounts, bytes, newest) and the top 10 accounts by size (account id, counts, bytes; never content) |
| `backup-purge-user` | `app`, `user` (account id), owner `password` | Removes one account's backups of that app. Audit `backup-purge-user` without the id. Accepts an `Idempotency-Key` |

Defaults: enabled, 1 MiB per backup, 3 versions, 5 MiB per account, 20 MiB per app.

## MySQL / MariaDB

`app_backup_settings` and `app_backups` are in `control-mysql.sql` (additive; import it again). SQLite creates them on first use.
