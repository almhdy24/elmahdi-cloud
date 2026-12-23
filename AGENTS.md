# AGENTS.md — elmahdi-fresh

Codex implements and Claude Code verifies afterwards.
Read this first. Keep it short and current; update it if a fact changes.

## What this is

"Elmahdi Cloud": a **personal-use** platform for the owner's own apps.
One owner, a handful of apps, no public sign-up for the console. It is not a multi-tenant SaaS.
Prefer simple and safe over general and clever. Do not add enterprise features.

## Layout (verify with `ls` before assuming)

| Path | What |
|---|---|
| `panel.almhdy24.com/` | Owner console: Vue 3 + TypeScript + Vite, hash router, English LTR (Google/Firebase console style). Source in `src/`. |
| `api.almhdy24.com/` | PHP API. Owner actions are POSTs to `/api/v1/owner/<action>`. App runtime lives under `/api/v1/projects/{project}/envs/{env}/...`. |
| `sdk/dart/` | Dart SDK for the apps. |
| `release/` | Built zips. Generated. Never edit by hand; rebuild. |
| `docs/` | `HANDOFF.md`, `UI-REDESIGN.md`, `DISK-USAGE.md`, `REVIEW-CHECKLIST.md`. |

Panel source map: `Shell.vue` (layout, nav, project switch), `api.ts` (state, `request`, `change`, `refresh`, types), `messages.ts` (error code to English text), `main.ts` (router), `components/{Dialog,Grid,Scopes}.vue`, 19 page components in `pages/` (`Activity.vue`, `Ai.vue`, `Analytics.vue`, `AppBackups.vue`, `Apps.vue`, `Config.vue`, `Database.vue`, `Email.vue`, `Feedback.vue`, `Keys.vue`, `Licenses.vue`, `Login.vue`, `Notifications.vue`, `Overview.vue`, `Providers.vue`, `Resources.vue`, `Settings.vue`, `Sync.vue`, `Usage.vue`). `Resources.vue` serves auth, storage and objects. Security and recovery redirect to the sessions and backups tabs in Activity.

## Commands

SDK (inside `sdk/dart/`) uses only `crypto` and `http` at runtime. Run `dart analyze` and `dart run test/<name>.dart` separately with cached dependencies.

Panel (run inside `panel.almhdy24.com/`):

```sh
npm ci           # for a fresh setup
npm run check    # vue-tsc --noEmit
npm run build    # vue-tsc --noEmit && vite build  ->  dist/
npm run dev      # 127.0.0.1:8787 ; the console talks to http://127.0.0.1:8788 when the hostname is 127.0.0.1
```

Node must be >= 20.19 (or >= 22.12). Vite 7, Vue 3.5, vue-router 4.6. Runtime dependencies are only `vue` and `vue-router`: keep it that way.

PHP: use `php -l <file>` on touched files and run only the targeted tests for the area you changed. Local PHP demo: http://127.0.0.1:8790/

## Production host facts (from the owner's Plesk PHP Settings screenshot, 19 Dec 2026)

Verify per domain; the screenshot was for `almhdy24.com` and the API/panel subdomains can differ.

- PHP 8.5.13, run as **FastCGI application**. Local tests ran on 8.5.12, so versions are effectively the same.
- `memory_limit` 128M, `max_execution_time` 30, `max_input_time` 60, `post_max_size` and `upload_max_filesize` 50M.
- `disable_functions`: `opcache_get_status, exec, passthru, proc_nice, proc_open, shell_exec, system, popen, pcntl_exec`. **Never call these.** No `du`, no shelling out.
- `open_basedir` = `{WEBSPACEROOT}/` and `{TMP}/`. Anything the code reads or writes must be inside the webspace or the temp dir.
- **`display_errors` is ON** and `error_reporting` is `E_ALL & ~E_NOTICE & ~E_DEPRECATED`. The API must not leak errors: turn it off at the PHP level (Plesk setting or a `.user.ini`) and make sure the app also forces it off in production. If a `.user.ini` is shipped, it must be denied from the web in `.htaccess`.
- `session.save_path` is `/tmp` (shared). Do not rely on PHP sessions for anything sensitive.
- Document root for the main site: `/home/almhdy24.com/httpdocs`.
- The host's disk quota is **not readable from PHP**. Anything about "disk budget" must be an owner-entered number (see `docs/DISK-USAGE.md`).

## Hard rules

1. **Never deploy, never touch production, never use live credentials.** Production is live: `api.almhdy24.com` serves the Waraqatak apps (`waraqatak`, `waraqatak-windows`, version 1.6.2) with real users. Every change to a public route, field or error code must be **additive** (new optional fields, new routes, new codes); never rename or remove one an installed app may use. Deploying is the owner's job, with the checklist in `docs/SYNC_RELAY.md`.
2. Never commit `dist-zip/`, `private/`, `writable/` or secrets such as `.env`, signing keys, API keys, SQLite files, backups, snapshots. Check `git status` before every commit.
3. Do not change an API request/response contract silently. If you must, update the API doc and the tests in the same commit.
4. `Dialog.vue`, `Grid.vue`, `Scopes.vue` and `api.ts` exports are shared across the panel, including pages you may not be touching. Change them **additively** (new optional props, new exports). Do not rename or remove existing exports/props. After any change to them, grep every page for usages.
5. UI text is English and the console is LTR. Code, comments, commit messages and docs are English. User-generated content (names, documents, notices) may be Arabic and renders with `dir="auto"`. New CSS uses logical properties (`inline-start`, `margin-inline-*`) and CSS variables.
6. No emoji icons. Inline SVG only, small and `aria-hidden` unless it carries meaning.
7. Small commits, one concern each, message `area: what` (for example `panel: danger tone for Dialog`).

## Working rules (apply to both agents)

- **Device limits.** The owner works from an Android phone (about 4 GB RAM) in Termux, which gets killed under memory pressure. Do **not** run Playwright, Chromium, Puppeteer, emulators, Docker or any other heavy tool. Allowed and cheap: `grep`/`rg`, `git diff`, `php -l`, `npm run check`, `npm run build`, targeted PHP scripts (`php test/<name>.php`). Run one heavy-ish command at a time. If something needs a real browser, write it into the "Manual checks for the owner" list in `docs/HANDOFF.md` instead.
- **Double check the Double check.** Before reporting any step as verified, verify the verification: re-run it a second way (different command, or read the result again from the file) and make sure it really tested what you claim.
- **Do not ask for approval on minor things.** Decide, proceed, and mention the decision in one line. Ask only when an action is irreversible or touches production.
- Be economical: do not re-read unchanged files, do not print large diffs or logs, summarise.
- When done with a phase, update the status table in `docs/HANDOFF.md` and commit.
