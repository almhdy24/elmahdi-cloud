# App lifecycle (archive, restore, delete, erase)

Implemented in `api.almhdy24.com/app/Cloud/AppLifecycle.php`, wired in `Projects::handle`, shown in the console under Apps.
Test: `php test/app-lifecycle.php`.

## States

```
active --app-archive--> archived --app-delete--> pending_delete --app-purge (7 days later)--> erased
   ^                       |                           |
   +-------- app-restore --+---------------------------+
```

`app_lifecycle(pid, slug, state, changed, purge_after, revoked_keys, was_enabled)` holds the state. A row exists only
while the app is archived or pending deletion. The table is additive: SQLite creates it on first use
(`AppLifecycle::install`, also in `platform.sql`); MySQL needs `control-mysql.sql` imported again (it only adds a table).

## Calls (owner console, `POST /api/v1/owner/<action>`)

All four need the session, the **owner password** (`Owner::dispatch`), the project `version` (stale check) and `app`.
Each bumps the project version.

| Action | Needs | Effect |
|---|---|---|
| `app-archive` | app is live | App switched off (`enabled=0`), every live key revoked and remembered (`revoked_keys`, stamped with the archive time), state `archived`. Nothing is deleted. |
| `app-restore` | state archived or pending_delete | App back to its previous `enabled` value; only keys revoked **by the archive** come back (`revoked = archive time`), a key the owner revoked earlier stays revoked; row removed. |
| `app-delete` | state archived, `confirm` = the App ID typed exactly | State `pending_delete`, `purge_after = now + 7 days`. Still reversible with `app-restore`. |
| `app-purge` | state pending_delete, retention over, `confirm` = App ID, no provider objects left | Erases the rows (below). |

## What an archived app does

- Every SDK call answers **410 `app_archived`** (a paused app still answers 404 `unknown_app`), before any key check.
- Its keys are revoked, so the key check would also refuse (`denied`).
- Owner changes are refused with 409 `app_archived`: edit (`application`), issue or rotate a key, publish a message
  (`notify`), email, AI route and trial settings. Restore first.
- Apps lists the state (`lifecycle`) and offers Restore, Delete… (typed ID) and, once the retention is over, Erase….

## Cascade of an erase

| Data | Rule |
|---|---|
| `apps`, `app_keys`, `keys` of the app | deleted (keys by the ids in `app_keys`) |
| `notices`, `usage_daily`, `ai_routes`, `app_storage`, `email_settings`, `email_log` | deleted |
| `crashes`, `crash_days` (events are only daily counters in `usage_daily`) | deleted |
| `trial_settings`, `trials`, `trial_claims` | deleted |
| `push_devices`, `push_topics`, `push_messages` | deleted |
| `feedback_tickets`, `feedback_replies`, `feedback_files` | deleted; their attachment blobs (store `files` rows, by id) deleted |
| `app_backup_settings`, `app_backups` | deleted; the backup blobs (store `files` rows, by id) deleted |
| Private store files of the app (`<pid>_<slug>.sqlite`, `.backup`, `.2.backup`, `.3.backup`, `.prerestore.backup`) | **moved** to `deleted-apps/` next to the control database, named with the erase time. One last copy; delete the folder by hand when it is no longer needed. |
| Shared stores (`share_auth` or `share_data` on) | the store is **never moved or emptied**: it belongs to the project. Only the blobs of this app's feedback attachments and backups, and local files attributed to this app (`file_sources`), are deleted from it. Accounts and documents of a shared store stay. |
| Licenses and their installations | project-wide, not per app: **kept** (a license is not owned by an app). |
| `idempotency` rows | not touched; they expire by themselves. |
| Objects at a provider (R2) | **not removed here**: the erase is refused with 409 `remote_files_remain` until they are deleted in Objects. |

## Safety rules

- No erase without an audit entry: `app-purge:<slug>` is written first, in the same transaction as the deletes; archive,
  restore and delete write `app-archive:<slug>` etc.
- Files are moved only after the database commit, so a failure never leaves rows without files.
- The erase needs: the owner password, the typed App ID, the retention period (7 days), and no provider objects left.
- **Backup step (documented, not automatic):** before requesting deletion, create a backup of the environment
  (Recovery > Create backup) and export what you need. The deleted private data file is kept in `deleted-apps/`.
  Copy that folder off the server if you want it kept beyond the host.

## Rollback of the feature

The table is additive. To disable the feature, stop calling the four actions; archived apps stay disabled with revoked
keys. Dropping `app_lifecycle` is safe only when no app is archived or pending deletion (otherwise restore them first).
