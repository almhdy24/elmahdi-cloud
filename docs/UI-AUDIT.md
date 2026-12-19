# UI audit against docs/UI-REDESIGN.md

Branch `ui-polish`, from commit 6fbd928. Method: read each file named below and grep for the claim; the status table in `HANDOFF.md` was not trusted. Line numbers are in the file named. "Done" means the code satisfies the line; nothing here was run in a browser.

## Phase 1: dangerous things

| Line | Status | Evidence / gap |
|---|---|---|
| 1.1 Dialog `tone`, `typed`, `description` | Done | `components/Dialog.vue:4` props, `:12` dev warning, `:20-23` typed input and red button |
| 1.1 `typedFor`, `isProd` in api.ts | Done | `api.ts:57-58` |
| 1.1 Typed confirm only in prod, tier 3 | Done | restore `pages/Activity.vue:156`; rotate/revoke `pages/Keys.vue:25`; pause and data services off `pages/Settings.vue:116`. Delete collection: no such API action, nothing to guard |
| 1.1 Every `:submit` dialog has a deliberate label | Done | grep for `<Dialog ... :submit` without `confirm` returns nothing |
| 1.1 Consequence text on destructive dialogs | Partial | only restore/backup have `description`. Delete file (`Resources.vue:124`), revoke licence, log out everywhere, delete document show a bare title |
| 1.1 Logout without confirm, keep logout-all | Done | `Shell.vue:78-84`, `components/OwnerSessions.vue:19` |
| 1.2 SecretDialog blocks Esc until acknowledged | Done | `components/SecretDialog.vue:10` (`cancel.prevent`, close needs `ack`) |
| 1.2 Copy with fallback, kind, scopes, public-key note | Done | `components/CopyValue.vue`, `SecretDialog.vue:12-18` |
| 1.2 Kind shown as human label | Partial | shows raw `public` / `server` |
| 1.2 Digest visible with copy | Done | `Activity.vue:26` |
| 1.3 Settings danger zone, diff confirm, no confirm for name only | Done | `Settings.vue:43` (`review`), `:58` danger zone, `:76` diff |
| 1.4 Env colours, PROD band, paused banner | Done | `Shell.vue:54`, `:85`; `style.css:95-101` |

## Phase 2: context and state

| Line | Status | Evidence / gap |
|---|---|---|
| 2.1 `#/p/:project/:env/:section`, `?app`, validation | Done | `main.ts:17-20`, validation in `beforeEach` |
| 2.1 `link()`, `cloud.last`, legacy redirect | Done | `api.ts:42`, `api.ts:80` writes `cloud.last`, `main.ts:46` |
| 2.1 `choose()` keeps params | Partial | keeps `app` and `tab` only, other query (for example `intent`) is dropped on purpose |
| 2.2 `loading` vs `refreshing`, bar, page stays mounted | Done | `api.ts:73-90`, `Shell.vue:66`, `:89` |
| 2.2 Local copies re-sync | Partial | Settings and Licenses watch the version. Keys, Apps, Email, Ai, Database keep one-time copies; they are only read when a dialog opens, so no stale data shown, but not verified for all |
| 2.3 Session expiry keeps drafts | Done | `api.ts:73` sets `sessionLost`, `components/Relogin.vue`, shown by `Shell.vue` |
| 2.4 Dialog error inline, page banner hidden | Done | `Dialog.vue:21`, `Shell.vue:86` |
| 2.4 Unknown error code text | Done | `api.ts:77` |
| 2.4 Clipboard try/catch | Done | only caller is `CopyValue.vue:5` |

## Phase 3: visual system and shell

| Line | Status | Evidence / gap |
|---|---|---|
| Tokens in `:root` | Done | `style.css:1-7` |
| `font-display: swap` | Partial | `style.css:8` only on the regular face, the bold face lacks it |
| Scope bar at top of `main` on every page | Partial | context is in the header and the `<small>` under `h1` (`Shell.vue:70-77`, `:92`); app select only on 6 sections; no real scope bar |
| Sidebar project card, test/prod switch, groups, no search | Done | `components/ScopePicker.vue`, `Shell.vue:15-19` |
| Header: refresh time, refresh button, owner menu | Partial | present (`Shell.vue:78-84`) but the `<details>` menu does not close on outside click or Esc |
| Skip link, nav label, focus h1, 44px targets | Done | `Shell.vue:53`, `:40`, `style.css:123` |
| Logical CSS properties | Done | no physical `left/right` in `style.css` |
| Reduced motion | Done | `style.css:105` (only the refresh bar animates) |
| Dark mode (optional) | Missing | skipped by choice |

## Phase 4: Overview

| Line | Status | Evidence / gap |
|---|---|---|
| Attention list with severity, action, empty line | Done | `pages/Overview.vue:29` |
| Disk and owner health rows | Done | `Overview.vue:38-43` (health fetched once on mount) |
| KPI cards with meter | Done | `Overview.vue:17`, `components/Meter.vue` |
| Recent activity, services, quick actions | Done | `Overview.vue:46`, template |
| First-run guidance (no app, no backup, paused) | Missing | only a link "تسجيل أول App"; no guided empty state |
| Pins removed | Done | no `localStorage` pins in pages |

## Phase 5: phone shell

| Line | Status | Evidence / gap |
|---|---|---|
| Bottom tab bar with More sheet | Done | `Shell.vue:99-106`, `style.css:144-146` |
| Scope sheet | Done | `Shell.vue:106`, `ScopePicker.vue` |
| Dialogs as bottom sheets, `dvh` | Done | `style.css:147` |
| Slim PROD band on phones | Done | `style.css:149` |

## Phase 6: pages

| Line | Status | Evidence / gap |
|---|---|---|
| 6.1 Create dialog | Done | `Shell.vue:111` |
| 6.2 Scopes presets and descriptions | Done | `components/Scopes.vue`, used in `Keys.vue` |
| 6.3 Activity, `describeAction`, redirects | Done | `pages/Activity.vue`, `api.ts:149`, `main.ts:21` |
| 6.4 Licences chips, permanent, copy as message | Done | `Licenses.vue:76-79` |
| 6.5 `formatBytes`, `formatState` | Done | `api.ts:133`; used in Resources, Overview, Activity |
| 6.6 Webhook copy | Done | `Providers.vue:26` |
| 6.7 Search | Done | server search `Resources.vue:23`, honest placeholders for files |
| 6.8 Usage | Done | `pages/Usage.vue` |

## Cross-cutting gaps found (not in a single phase line)

- Loading is the bare text "جارٍ التحميل…" (`Shell.vue:89`), no skeleton; layout jumps on first load.
- No shared primitives: buttons, chips, banners, empty states, toasts are all hand-styled CSS classes; the toast has no tone (`style.css:39-40`, `#notice.error` is never set).
- Seven pages (Ai, Analytics, Apps, Config, Database, Email, Keys) use raw codes and English labels in headers and cells (`Keys.vue` shows `public`, `server`, raw scopes JSON; `Config.vue` shows raw types).
- Users admin: the per-user view, "delete user" and "force logout" are only buttons in a grid (`Resources.vue:104-106`). The API has no owner action for deleting a user (`Identity.php:159` allows only enable, disable, disconnect), so deletion goes under API requests.
- Config page does not show the forced-update and maintenance reserved keys (`min_version`, `maintenance`, `maintenance_message`) as such; they are just entries.
- Keys page has no SDK quickstart.
- Crash list in Analytics is a bare grid without stack or detail (`Analytics.vue:58`).
- Owner health shows only as attention rows; the PHP facts and integrity are not shown.
