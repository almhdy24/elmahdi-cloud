# Gap analysis: API versus console

Built from the action list in `Projects.php`, `Platform.php`, `Owner.php`, `PushAdmin.php`, `FeedbackAdmin.php`,
`AppBackup.php`, `AppLifecycle.php` and from `grep` of the console sources. "Exposed" means a page calls the action.

## API actions the console exposes

`view create settings application issue rotate revoke draft publish rollback backup restore collection document file user
license license-policy trial-settings trial-reset connector email-settings ai-route notify withdraw disk health
push-send push-list push-devices push-purge push-test feedback-list feedback-get feedback-update feedback-reply
feedback-delete feedback-export backup-settings backup-stats backup-purge-user trash trash-list trash-restore trash-purge`
and, new on this branch, `app-archive app-restore app-delete app-purge backup-download client-info`.

## Gaps (console missing something the API can do, or neither can)

| Capability | API | Console | Gap |
|---|---|---|---|
| Delete or archive an app | **added** (`AppLifecycle`) | **added** (Apps) | closed |
| Rename an app | `application` edit (name) | Edit dialog | none |
| Delete a key | only `revoke` / `rotate` (a revoked key stays listed, latest 100 shown) | Rotate, Revoke | no delete; harmless, list is capped |
| Expire or delete an in-app message | `withdraw` (sets inactive); expiry by `days` | Notifications list has Withdraw | no edit of a sent message; rows older than 30 days after expiry are purged on the next publish |
| Environment management | `create`, `settings` (pause), trash | yes | no rename of an environment ID (by design) |
| Provider configuration | `connector` (fcm, resend, r2, openai, gemini) | Providers page, Test for fcm | credentials are per environment, not per app (F-04) |
| Installation block or delete | push opt-out per installation, `push-purge` by rule; license `release` | Devices list, Purge | no "block this installation" and no delete of one device |
| Feedback status and spam | `feedback-update` (new, open, resolved, spam, labels, note) | yes | none |
| Feedback reply, export | yes | yes | export only for feedback |
| License operations | issue, invite, extend, revoke, release, cancel | Licenses page and `license-admin` | trials list per app only in the console |
| Backups | create, restore (3 kept), download, per-user app backups | Activity: create, download, restore | **closed for the data store** (F-11). Console state (keys, licenses, apps) is not in these backups: export the MySQL database from Plesk |
| Audit log | `audit` rows with action names only | Activity shows the latest 40 | no paging, filter or export |
| Admin users and roles | single owner (password, TOTP) | Security page lists sessions | none by design (personal use) |
| Data export | `feedback-export` only | Feedback | no export of users, documents, files, usage or crashes |
| Usage in local time | UTC days | UTC labels | Khartoum users see day changes at 02:00 local (I-05) |
| Push audience safety | dry run returns audience size and `allowed` | composer shows the size, a confirmation and asks for the password for anything beyond one installation | closed (F-07) |
| How the server sees the client | `client-info` (address, proxy header names, trusted proxies, rate-limit bucket) | Activity, Sessions | **added** for F-03 |
| Source safety net | `tools/backup-source.sh` (archive and git bundle, no secrets) | command line | **added**; the repo has no remote |
| Console state backup (keys, licenses, apps, sessions) | MySQL only | none | not in the console; export from Plesk, and keep `owner.php` offline (F-18) |
| Push provider not configured | `connector_disabled` 503 | page shows a not-configured state | none |

## Reverse (console calls the API cannot satisfy)

None found: every `change()`/`request()` literal in the console resolves to an action in the list above (checked by a
script comparing both sets; calls built from variables such as `change(action.value)` in `Config.vue`, `Keys.vue`,
`Activity.vue` were checked by hand).
