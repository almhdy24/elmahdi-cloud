# Trash: delete an environment or a project safely

One owner, a few apps. Deleting is a two-step act: **Move to Trash** (reversible, 30 days) then **Delete permanently** (not reversible).

## Move to Trash

Console: Project settings > danger zone > "Move environment to Trash" or "Move project to Trash" (all environments of the project). Needs the owner password and the typed name (`project/env`, or `project`). Owner action `trash`.

What happens at once:

- Every app route answers `410 project_trashed`: config, flags, notices, events, crash, auth, database, storage, objects, push, licenses (redeem, check, trials, admin), mail, AI, signed downloads and the Resend webhook. Keys keep existing but cannot be used; nothing is revoked.
- Every owner action on it (view, settings, keys, push-send ...) answers `410 project_trashed` except the Trash actions. It disappears from the scope picker and the default environment.
- Nothing is deleted. `projects.trashed_at`, `purge_after` (= now + 30 days) are stored; the `enabled` flag is untouched, so Restore returns it exactly as it was (a paused environment comes back paused).
- The name stays reserved: `create` answers `409 trashed`. It still counts toward the limit of 12 environments. It still occupies disk (Usage and disk keeps measuring it).
- Push sends and trial/license work cannot start (they go through the same `find()`); the R2 retry queue only runs for the environment's own app requests, which are refused.

## Restore

Project settings > Trash > Restore (`trash-restore`). Works until the item is erased, including on day 29. Refused with `purging` once a permanent delete started. No password.

## Delete permanently

Project settings > Trash > Delete permanently (`trash-purge`): password, typed `project/env`. Allowed only for an item that has been in Trash for at least 60 seconds (`too_soon`). The call takes the exclusive gate lock (like Restore backup): while an app request is running it answers `503 busy`; retry in a moment.

Order, so a failure never loses track of anything:

1. Marks the item as purging (restore is refused from now on).
2. R2: every object of the environment is queued in `remote_cleanup` and deleted with the existing retry code, within 20 seconds. If R2 or its credentials do not answer, the reply is `{purged:false, remote_remaining:n}` and **nothing else is removed**: call again later. `abandon_remote:true` ("skip the cloud files") deletes the rest without touching the bucket; the objects stay there and the audit row says `trash-purge-abandoned`.
3. Files: `<id>.sqlite` (+ `-wal`, `-shm`, `-journal`), `<id>.backup`, `.2.backup`, `.3.backup`, `.prerestore.backup`, temporary files, and the per-app files `<id>_<app>.*`.
4. Console rows, one transaction: keys, app_keys, releases, apps, app_storage, connectors (secrets), ai_routes, usage_daily, notices, remote_files/remote_cleanup, email_settings/log/suppression/events, licenses/installations/license_events, trial_settings/trials/trial_claims, push_devices/topics/messages/tokens_cache, crashes/crash_days, idempotency rows of the environment, audit rows, and the project row. Then an owner-level audit row `trash-purge:project/env` is written.

Repeating the call is harmless (`{purged:true, already:true}`). If step 3 fails (`purge_failed`) the item stays and repeating the purge finishes it. After the purge the name is free again and a new environment gets a new random id.

## Automatic purge

On the next owner request after `purge_after`, up to two expired items are erased with the same code (12 s budget, R2 included). If an app request is running, or R2 does not answer, the item is simply tried again on a later request. Each success writes `trash-auto-purge:project/env`. Nothing runs without an owner request: there is no cron job.

## Backups do not cover this

Console Backups copy an environment's SQLite file. Apps, keys, licenses, provider secrets, usage and push devices live in the console database and are **not** in any backup. A permanent delete removes them for good. Export the console database (phpMyAdmin) first if you may want them back.

## Schema

Three nullable integer columns on `projects`: `trashed_at`, `purge_after`, `purge_started`.

- SQLite (local, tests): added by a lazy forward-only `ALTER TABLE` on the first owner request (`Db::hasColumn` check).
- MySQL/MariaDB: `control-mysql.sql` creates them for new databases. For an existing database run the `ALTER TABLE` from `docs/DEPLOY-PLESK.md` (step 2b.3b) once. Until then the code works without the columns (nothing is ever trashed, apps are unaffected) and Trash actions answer `409 schema_outdated`.

## Not covered here

Trashing only the data of one app (apps cannot be trashed, only environments), and the Dart SDK has no special handling: `410 project_trashed` is a `CloudError` with `status 410`.
