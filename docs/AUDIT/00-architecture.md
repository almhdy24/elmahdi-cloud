# Architecture (audit map)

Verified by reading `api.almhdy24.com/app/Config/Routes.php`, `Controllers/Gateway.php`, `Cloud/Projects.php`, `Platform.php`,
`Owner.php`, `Budget.php`, `Meter.php`, `PushAdmin.php`, `Fcm.php`, `preflight.php` and `docs/DEPLOY-PLESK.md` on the
`audit/fixes` branch. Anything not read yet is marked.

## Components

| Part | What | Where |
|---|---|---|
| API | CodeIgniter 4 front controller, one controller `Gateway`, all logic in `app/Cloud/*` | `api.almhdy24.com/` |
| Console | Vue 3 + Vite static site, hash router, talks to the API with a cookie session | `panel.almhdy24.com/` |
| Control database | SQLite (`writable/cloud/control.sqlite`) or MySQL/MariaDB (`control-mysql.sql`) | one for the whole platform |
| Environment stores | one SQLite file per environment `<pid>.sqlite` (documents, files, accounts); `<pid>_<slug>.sqlite` for an app with private data | `writable/cloud/` |
| SDK | Dart client (`sdk/dart`) vendored into the apps | `sdk/` |
| License admin | Node.js back office using the license admin API with a server key | `license-admin/` |
| Providers | FCM (HTTP v1), Resend or SMTP, Cloudflare R2, AI providers; credentials sealed in `connectors` | outbound only, hosts fixed in `ProviderHttp` |

## Trust boundaries

1. **Internet to API.** Two credentials exist: the owner session (cookie `__Host-ec`, `SameSite=Strict`, `HttpOnly`,
   header `X-Cloud-Console: 1`, exact panel origin, password + TOTP login) and app keys (`X-Project-Key`, `ecp_` public or
   `ecs_` server, stored only as `sha256("app/<slug>\0<key>")`, scoped per app and per key).
2. **API to disk.** Everything under `writable/` (outside the web root: only `public/` is the document root).
3. **API to providers.** Outbound HTTPS to fixed hosts; secrets decrypted only inside the request.
4. **Console to API.** CORS allows one origin (`https://panel.almhdy24.com`) with credentials; app routes allow only the
   app's own web origin or none for native apps.

## Environments and tenants

A *project* has *environments* (`projects` row per project+env, own `id`, own keys, apps, data files). Keys are looked up
by `(pid, digest)`, so a key of one environment never matches in another. Apps belong to one environment (`apps(pid,slug)`).
There is one owner; there is no multi-tenant user model.

## Route inventory

| Route | Methods | Auth | Scope / gate |
|---|---|---|---|
| `/`, `/api/v1/health` | GET | none | public status only |
| `/api/v1/owner/{action}` | POST, OPTIONS | owner session (except `login`) + `X-Cloud-Console` + panel origin | password re-entry for `issue rotate restore license license-policy trial-settings trial-reset application ai-route connector email-settings push-purge trash trash-purge feedback-delete backup-purge-user app-archive app-restore app-delete app-purge`; file delete; limits: 120/min per IP, 10/min per IP and 30/min global on credentials |
| `/api/v1/projects/{p}/envs/{e}/apps/{a}/config`, `flags`, `notices` | GET, OPTIONS | public or server key | `config.read`, `flags.read`, `notices.read` |
| `.../database/{part}` | GET, POST | key + account token | `documents.read/write` |
| `.../auth/{part}` | POST | public key | `auth.start`; per-IP 12/min, per-email limits |
| `.../licenses/{redeem,check}` | POST | public key + installation key | `licenses.use` |
| `.../licenses/trial/{start,status}` | POST | public key + installation key | `licenses.use` |
| `.../licenses/admin/{op}` | POST | **server key only** | `licenses.manage`, idempotency on writes |
| `.../push/{register,unregister,topics,preferences}` | POST | public key + installation key | `push.register`; 60/min per IP, 30/min per installation |
| `.../feedback/{send,attach,mine}` | GET, POST | public key + installation key | `feedback.write`; 10 sends/min per IP, 10 tickets/day per installation |
| `.../backup/{part}` | GET, POST | public key + account token | `backup.use` |
| `.../storage`, `objects`, `app-storage` | POST | key + account token | `files.*`, `objects.*` |
| `.../ai`, `mail`, `events`, `crash` | POST | key (`mail` server only) | `ai.use`, `mail.send`, `events.write`, `crash.write` |
| `.../files/{id}` | GET | signed query `expires` + `sig` (HMAC) or public file | none else |
| `.../feedback-files/{id}/{app}` | GET | signed 5 minute link made by the owner | HMAC only |
| `.../webhooks/resend` | POST | Svix signature | verified in `ResendWebhook` |

Per-app ceilings: `requests` per day (`apps.daily`), 1200/min budget per app, 240/min per user. Body limits per service in
`Gateway::BODY_LIMITS`.

## Owner actions (Projects / Platform / PushAdmin / FeedbackAdmin / AppBackup / AppLifecycle)

`view create settings application app-archive app-restore app-delete app-purge issue rotate revoke draft publish rollback
backup restore collection document file user license license-policy trial-settings trial-reset connector email-settings
ai-route notify withdraw disk disk-settings health trash trash-list trash-restore trash-purge push-send push-list
push-devices push-purge push-test feedback-list feedback-get feedback-update feedback-reply feedback-delete feedback-export
backup-settings backup-stats backup-purge-user` plus the Owner ones (`login logout logout-all sessions disconnect-session`).

## Storage layout (`writable/cloud/`)

`owner.php` (hash, TOTP secret, signing key; mode 0600), `control.sqlite` or MySQL, `<pid>.sqlite`, `<pid>_<slug>.sqlite`,
`<pid>.backup` (+ `.2`, `.3`, `.prerestore`), `rate-xx` (256 rate-limit files), `gate.lock`, `deleted-apps/` (new).

## Background work

None runs by itself. Cleanup happens inside requests: trash sweep on an owner request when due, usage and notice
retention while writing, push messages older than the retention at the next send, crash and email log retention on write.
There is no cron.

## Not yet read in full at the time of writing

`Identity`, `Licensing`, `LicenseAdmin`, `Feedback`, `FeedbackAdmin`, `AppBackup`, `Objects`, `Data`, `SqliteDatabase`,
`Flags`, `Ai`, `TransactionalMail`, `Connectors`, `ProviderHttp`, `Trash`, `Trials`, `Analytics`, `Crashes`, `Health`,
`DiskUsage*`, and the whole console except Apps. See `COVERAGE.md` for the exact status of every file.
