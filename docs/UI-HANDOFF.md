# UI handoff (branch `ui-polish`, from 6fbd928)

> Rounds 1 to 4 below describe the Arabic RTL console. Round 5 (branch `english-ltr`, at the end of this file) replaced it with an English LTR console. Older Arabic quotes are history, not current UI text.

Scope: `panel.almhdy24.com/src`, `docs/UI-*.md`, panel release zip. No PHP, SDK or `HANDOFF.md` edits. Nothing was run in a browser; checks were `vue-tsc`, `vite build`, grep and reading.

## Status

| Step | State | Notes |
|---|---|---|
| 1 Audit | Done | `docs/UI-AUDIT.md`. Codex's phases 1 to 6 were mostly really there; gaps listed in the audit. |
| 2 Design system | Done | `components/ui/` (Button, Badge, Card, Field, EmptyState, Skeleton, InlineBanner, Toast, SegmentedControl, Sheet, Icon), `ui.css`, `docs/UI-SYSTEM.md`. |
| 3 Audit gaps | Mostly done | Done: skeleton on first load, owner menu closes on outside click and Esc, consequence text on destructive dialogs (delete file, revoke licence, log out everywhere, delete document, user actions), human key-kind label in the secret dialog, `font-display` on the bold face, focus returns after `Dialog`, first-project button when nothing loads. Not done: real scope bar at the top of `main` (decision below). |
| 4 Rebuild pages with primitives | Partial | Used on: Overview, Config, Keys, Resources (users), Analytics (crashes). Empty states with a next action on Apps and Keys; human labels on Apps, Email, Config, Keys. Still on the old classes: Database, Email, Ai, Notifications, Licenses, Providers, Usage, Settings, Login. |
| 5 New capability surfaces | Done except API gaps | Per-user sheet with search over all accounts (disable, enable, end sessions, grant licence); Overview health card (host and provider state from `owner/health`); Config card for maintenance and forced update (edits the reserved draft keys, publish still required); crash detail sheet; Keys page Dart quickstart for four client areas. |
| 6 Microcopy | Partial | Per-action success toasts (`api.ts` `done`), first-run steps on Overview. Verbs and labels were already specific. |
| 7 CSS polish | Partial | dvh sheets, skip link, focus return, reduced motion, overflow safety net, swap fonts were checked or added. Not verified on a device. |
| 8 Build and release | Done | see "Verification". |

## Finding: adding an environment to an existing project

The API already supports it. `Projects.php:159` (`create`) checks only that the pair (project, env) is new (`duplicate` 409) and that fewer than 12 environment rows exist in total (`project_limit`), then inserts a row with its own id and its own SQLite file (`Store::init`). It takes `project`, `env`, `name`, optional `description`, needs no password, writes an audit row `create`. So "add prod to project A" is `create` with A's id, `prod` and A's name. Confirmed by reading the code, not by a test (existing tests only create first environments). The old console dialog allowed it only by retyping the same Project ID and did not say so. Note: the 12-row limit counts environments of all projects together.

Built in the console: two dialogs, "مشروع جديد" (name, live-validated slug, first environment, default test) and "إضافة Environment" (existing project, free environments only plus custom, note that data, users, keys and licences are separate). Entry points: the project card and the phone scope sheet (`ScopePicker`), and an Overview banner when a project has one environment. After creation the router switches to the new environment (PROD band appears for prod), and Overview shows first-run steps (services, app, publish config, key, backup). Also fixed: `change()` read the selected project's version and failed when no project existed, so "إنشاء أول Project" could not work.

## Decisions (minor, made without asking)

- No separate scope bar. The header (desktop) and the phone scope button already show project, environment and, on the six data sections, the app select. A bar on every page would repeat it and the app scope only matters on those sections.
- Maintenance and forced update are plain reserved config keys (`min_version`, `maintenance`, `maintenance_message`, `Flags.php`). The console edits them in the draft with the existing `draft` action and shows the published value next to the draft. No new endpoint.
- `Sheet` is used for read-only pickers and detail views; `Dialog` stays the only thing that submits.
- Quickstart snippets use the public `ecp_` placeholder, never a real key. Platform comes from the app record.
- Toast tone exists (`inform(msg,'danger')`) but errors still use the inline banner and dialog error, as before.
- Release zip is built with fixed timestamps (1980-01-01), sorted, from `dist/` only.

## API requests (not built, nothing invented)

- Owner action to delete an end user (today `user` accepts only enable, disable, disconnect, `Identity.php:159`), with owner password, audited.
- Owner-visible per-user detail: last login, session count, device list, document and file counts.
- Owner-visible forced-update status per app and version (today only apps see the computed `status`).
- A provider test-connection action (health reads host state only).
- Not implemented in the API, so no UI: push notifications, user-data export, payments hook, per-user AI caps, web SDK snippets.
- Crash list: the view returns at most the stored rows; a delete or "mark resolved" action would help.

## Remainder, in priority order

1. Move Database, Notifications, Licenses and Providers headers and empty states onto `EmptyState`, `Badge`, `InlineBanner` (replace `.warning` paragraphs and raw status text).
2. Replace bare "نشط/متوقف" and raw `provider`, `backend`, `scopes` strings in Apps, Ai, Email, Database grids with `Badge` and glossary terms.
3. A `Field` pass over the long forms (Apps, Email, Ai route) so hints and errors sit under each control.
4. Phone-width review of Apps and Licenses dialogs (long forms) on a real device.
5. Refresh the Overview health call after a refresh (it runs once on mount).
6. Optional: dark palette from the same tokens.

## Verification

- `vue-tsc --noEmit` and `vite build` run with node directly: both pass.
- `release/panel.almhdy24.com.zip` rebuilt from `dist/`; `SHA256SUMS` panel line refreshed and `sha256sum -c` is OK for all three zips.
- Zip vs `dist/`: 31 files each, every entry's SHA-256 equal (`unzip -p` against `sha256sum` of the file); no `node_modules`, source maps or `.env` inside.
- Vite on 8787 answered 200 after the last commit.
- Release zips are not tracked in git (ignored), so only the file on disk changed.

## Manual checks for the owner (phone browser, port 8787)

1. Overview with no app: the "ابدأ من هنا" steps appear; after registering an app they disappear.
2. Overview: health card shows PHP version, integrity and provider states; the local API must be running for it.
3. Config: open the maintenance card, enable maintenance with a message, save, confirm the "not published" banner, publish, and confirm the badge turns "مفعّل".
4. Config: set a bad min version such as `1.x`, confirm the field error and that nothing saves.
5. Keys: pick an app and check the four snippets show the right project, env and app, and a warning for missing scopes; copy works.
6. Auth section: search by e-mail for an account outside the newest 100; open "عرض"; disable and end sessions; check focus returns to the button.
7. Analytics: open a crash row and read its stack; Esc closes the sheet.
8. At 360px width: no sideways scroll on Overview, Keys, Config, Auth; bottom tab bar and the owner menu (closes on outside tap).
9. Delete a file: dialog shows red verb, consequence text and the password field.
10. Expire the session in another tab, then submit a dialog: re-login keeps the typed fields.

---

# Visual refresh v2 (warm paper), round 3

| Step | State | Notes |
|---|---|---|
| 1 Tokens and primitives | Done | New tokens in `style.css :root` plus a v2 block at the end of `ui.css` (radii 20/14, elevation, press, sheet slide, toast slide). Old v1 values are kept only as a comment, not as live aliases, because every use goes through the variable names which kept their names. |
| 2 Shell | Done | One pill (project name + coloured environment label) opens the scope sheet; icon-only refresh with `aria-label`, spinning while loading; owner menu is a user icon. PROD band has a warning icon. Env chips: prod amber, test blue, dev neutral. |
| 3 Overview | Done | Hero (state in words, last refresh in Khartoum time, requests / storage / errors), attention card with count badge and full-width action per row, "ابدأ في N خطوات" stepper with progress bar and whole-row links, KPI cards, compact single-environment banner (text, then button below). |
| 4 Language pass | Mostly done | Glossary applied by exact-string replacement across all pages, dialogs and tabs (117 of 122 patterns matched at least once). English kept only for identifiers and where the owner needs the term (Webhook, Origin, Bucket, Token, JSON, R2, SMTP). Not done: raw English inside `messages.ts` error texts and the DB schema editor field names. |
| 5 Direction | Done | `formatQty`, `formatOf`; Usage, Resources and Database quantities use isolated units; dates and times use Western digits, Africa/Khartoum. The reported "1000 MiB من 1.04 MiB" is replaced by the sentence "استُخدم X من ميزانية Y (Z%)" with each value isolated. I could not reproduce the reversal without a browser; the old template printed used then budget, so the likely cause was bidi reordering of the bare "من" between two Latin runs. |
| 6 Layouts | Mostly done | Attention rows, stepper rows (chevron, tint), grouped More sheet (البناء، التفاعل، الإدارة), Usage hero + labelled bar + legend rows with value and percent, App registration form with group headings, plain-Arabic sharing options. The primary action is already sticky in `Dialog`. |
| 7 Other pages | Partial | All pages pick up new tokens, radii, elevation, labels and Arabic headers. Layout-level rebuild with `EmptyState`/`Badge` still pending for Database, Notifications, Licenses, Providers, Settings, Activity (see remainder). |
| 8 Verify | Done by reading | Contrast computed (below), build and zip below. No device test. |

Contrast (computed with the WCAG formula): muted on surface 5.56, on bg 5.06; text on bg 13.5; white on brand 7.7, on action 6.43, on danger 5.44; accent-ink on accent-soft 8.5; warn-ink on warn-soft 6.35; danger-ink on danger-soft 11.75; info 7.93; ok-text on ok-soft 6.31; input border on white 3.5 (raised from 2.1 by changing `--border`).

Decisions: no Tajawal Medium (no install attempted, avoids risking the dev server); weight 500 is regular. Greeting has no personal name because the console does not store one. "Today" figures in the hero use the same usage rows as the KPI cards.

Remainder, in priority order: (1) Database, Notifications, Licenses, Providers, Settings and Activity onto `EmptyState`/`Badge`/`InlineBanner`; (2) Arabic error texts in `messages.ts`; (3) dark theme from the same tokens; (4) device review of the Overview hero at 360px.

Owner checks on the phone: Overview hero colours change with state (create a pause or old backup to see amber/red); stepper rows are tappable across the whole row and the next step is highlighted; the pill in the header opens the scope sheet and shows إنتاج in amber; refresh icon spins; More sheet has three titled groups; Usage page shows the sentence, one bar and a legend row for every segment; digits are Western everywhere; times say Khartoum; input borders are visible; nothing scrolls sideways at 360px; Config, Keys, Apps and Analytics read in Arabic.

---

# Round 4: console soul (v3)

## Step A: crashes and bugs

- **Root cause of "Cannot read properties of undefined (reading 'some')":** my own getting-started stepper read `data.keys.some(...)`, but the Overview view returns only `keys_active` (a count); `keys` exists only in the Keys section (`Projects.php` view per section, `Platform::view`). Fixed (`keys_active>0`) and made structural: `normalizeView()` in `api.ts` fills a safe default for every field the UI reads (lists, counters, `published`, `report`, `templates`, `local_usage`, `selected.services/draft`, app `scopes/allowed_backends/limits`). It is called where the view is stored. `parseList()` replaces unguarded `JSON.parse` of key scopes and config drafts.
- **Fault panel:** `app.config.errorHandler` and `onErrorCaptured` in `Shell.vue` set `fault`; the page area shows "تعذّر عرض هذه الصفحة" with a collapsed LTR technical detail, "إعادة المحاولة" and "العودة إلى النظرة العامة". `friendly()` makes sure only Arabic text reaches banners; any other exception shows a generic Arabic line.
- **Quantities:** pure functions in `src/format.ts` (`formatQty`, `qtyBytes`, `formatOf`, `pctOf`, `bytesText`, `relTime`). "used / limit" is one isolated LTR unit, used first. A limit of 0 or missing prints "· بدون حد", has no percentage and no progress bar (`pctOf` returns null; Overview tiles skip the meter). Migrated: Overview tiles, Storage, Database, Usage (local/R2 quota cell), R2 quota cell. Remaining places print a single value, not two numbers.
- **Visual:** circle and greeting removed; remaining English phrases translated; reasons added for disabled controls (Settings save, AI route app, App platform, Licence binding; others already had one).
- **SSR smoke harness:** `npm run test:ui` (`node test/ui/run.mjs`) loads every page and the Shell through Vite's `ssrLoadModule` in middleware mode (no port) and renders with `vue/server-renderer` against 7 fixtures in `test/ui/fixtures` (empty project, no apps, minimal, full, paused prod, errors and warnings, missing fields), plus pure-helper checks. It fails on a throw, on "undefined", "NaN", "[object", "Cannot read", "TypeError", or a raw English alert. 139 checks pass. **Second check that it works:** I temporarily restored the old `data.keys.some` and removed `keys` from the defaults; the harness failed with the owner's exact message on the empty-project, no-apps and Shell cases, then passed again after `git checkout`. Fixtures are hand-built from the View types, not from real data. Vue renders a missing value as an empty string, so the harness cannot see a bare `{{ x }}` of undefined; it catches throws and string concatenations.

## Step B: console shape

| Item | State |
|---|---|
| B1 Page anatomy | Done in `Shell.vue` for every page: breadcrumb (project / environment / target / page), title, one-line description, collapsible "كيف يعمل هذا؟", section tabs (Storage: محلي / R2). Pages keep their own toolbar below; a per-page primary action slot in the header was not built. |
| B2 Overview | Done: slim status strip (dot + shape + words, Khartoum time, inline stats), 2/4-column tiles, services list with status dot and chevron, activity with relative time (tap shows the absolute time), attention only when non-empty, stepper collapses to "الخطوات الأولى N من M" past half and disappears when complete. Sparkline and trend arrow: not built, because the Overview view only has today's usage rows (no history); add when the API returns seven days. |
| B3 Tables | Done: sticky header, dense rows, status words get a shape dot, ID-like columns monospace with a copy button (desktop), phones get flat compact rows instead of cards. Not done: row action menu and column sorting (the API sorts server-side only). |
| B4 Desktop | Partly: the fixed rail with groups, the top bar (project pill, search, refresh, owner menu), max width 1180 and a `.grid-12` utility exist; side-by-side detail panels were not built. Checked by reading CSS at 360, 768, 1024, 1440 only. |
| B5 Search | Done: Ctrl or Cmd+K palette on desktop, full-screen on phones, pages, apps, keys (keys only when the Keys section data is loaded), recents, account-search shortcut to Authentication; combobox/listbox roles and arrow keys. Users are not searched live from the palette. |
| B6 Soul | `CodeSnippet` used for SDK quickstarts and the app base URL; relative times; help text; density toggle (مريح / مضغوط, `localStorage` `cloud.density`). Webhook URL on Providers still uses the old copy control. |
| B7 Other pages | They get the new anatomy, tokens, labels and dense tables; `EmptyState` layouts for Database, Notifications, Licenses, Providers, Settings, Activity are not rebuilt. `messages.ts` translated (Schema, Collection, Backends, Android). |
| B8 Dark theme | Not started. |

Owner phone checklist (additions): open Overview of an environment with no keys (no error banner; steps show "أصدر مفتاحاً" as pending); read the strip and 2-column tiles; tap a time in "آخر النشاط"; tap the magnifier and type "keys"; use the owner menu to switch density; open Storage and use the two tabs; check a tile with no limit shows "· بدون حد" and no bar; trigger a failed request and confirm the message is Arabic.

Remainder in priority order: (1) Overview history and sparkline once the API offers it; (2) Database, Notifications, Licenses, Providers, Settings, Activity onto `EmptyState`/`Badge`; (3) per-page primary action in the page head and row action menus; (4) side-by-side detail panels on desktop; (5) dark theme; (6) Prettier is still deliberately not used.


# Round 5: English, LTR, Google-console style (branch `english-ltr`)

Supersedes the language and palette rules of rounds 2 to 4 (glossary, "developer Arabic", warm paper, RTL). Structure from round 4 is kept: page anatomy, `normalizeView`, error boundary, quantity helpers, SSR harness, density, search, layout.

## What changed

| Area | State |
|---|---|
| Direction and language | `index.html` is `lang="en" dir="ltr"`. Every user-facing string is English: pages, dialogs, tabs, nav, empty states, helpers, toasts, `messages.ts`, aria labels, the PROD band, the first-run guide. No Arabic character remains in `src/` (scanned by the harness; dist has none either). `AGENTS.md` rule 5 now says UI English, user data may be Arabic. |
| User text | Names, documents, notices, emails render in `<bdi>`, `dir="auto"` inputs or table cells (Grid wraps cells in `<bdi>`). Tajawal stays as a fallback for Arabic glyphs only (`unicode-range`). The harness renders Arabic and mixed fixtures and fails if user text lands outside a direction-aware element (verified by a negative run: replacing the Grid `<bdi>` with `<span>` produced 6 failures, then restored). |
| Visual system | Neutral tokens (bg `#F8F9FA`, accent `#1A73E8` family, status colours, 8px radii, borders instead of shadows, shadows only for menus and dialogs). Old token names are mapped, no page CSS changed. System font stack (Inter, Roboto, system-ui), 14px body, 13px tables, weight 500, mono stack for identifiers. No font was added, no dependency changed. |
| Layout | Top app bar 56px (menu button on phones, logo, `project / env` picker, search with Ctrl/Cmd+K, refresh, help, account). PROD band stacks above it. Left navigation 256px from 1024px up with Build, Engage, Manage groups; below 1024px the bottom tab bar (Home, Config, Keys, Activity, More). Content max width 1280. |
| Tables | Row actions moved into a three-dots menu (`Grid` `inline` prop keeps them visible; used for owner sessions). Status chips with dot and word, 48px rows (36px compact), copy button on hover, sticky header inside a height-limited scroller on desktop. Keys got a Status column. |
| Errors | `UiError` marks messages written for the owner; anything else becomes "The operation failed. Try again." Chip shows code and HTTP status. Error banner has Retry. |
| Dates and numbers | `GMT+2 (Africa/Khartoum)` label, `en-US` formatting, relative time with absolute on tap and ISO-8601 in the audit log, `50,000` grouping, "No limit" and "Not allowed (limit is 0)". |
| Docs | `docs/UI-SYSTEM.md` rewritten (tokens, layout, content style guide, term table). Verb table in `docs/UI-REDESIGN.md` replaced with English verbs. |

## Decisions made without asking

- `--border` is `#9AA0A6`, darker than the requested `#DADCE0`, which stays as `--line`. Input edges need 3:1 contrast.
- Navigation switches to the phone layout below 1024px (was 820px), so tablets get the bottom tab bar.
- The scope picker left the sidebar; the app-bar pill opens it in a dialog at every width.
- `L()` and `isolate()` are identity functions now (kept so call sites did not change).
- Error code chips and HTTP status are shown for known and unknown codes.

## Not done (and why)

- Dark theme: the brief says only after everything else; tokens make it one block, not started.
- Overview sparklines: the `view` payload carries no daily history. Analytics has it; wire it when the API adds a 7-day series.
- Toolbar filter chips, column picker and export: no page has the data model for them; search, refresh and density exist.
- Side detail panels and the 12-column layout beyond the existing `.grid-12` utility.
- Checked by reading CSS and SSR output only: nothing was opened in a browser.

## Verification (run from `panel.almhdy24.com`)

- `node node_modules/vue-tsc/bin/vue-tsc.js --noEmit`: clean.
- `node test/ui/run.mjs`: 2229 checks, 0 failures (1887 hostile renders over 111 variants, plus Arabic and mixed fixtures and the source scan).
- `node node_modules/vite/bin/vite.js build`; Vite on 8787 answers 200 for `/`, `Shell.vue`, `ui.css`, `style.css`.
- `grep -rP '[\x{0600}-\x{06FF}]' src dist` over `.vue .ts .css .html .js`: 0 files.

## Owner phone checklist (port 8787, English console)

1. Open the console: left-to-right, white app bar with `EC Elmahdi Cloud`, a `project / Test` chip, a search field (icon only on phones).
2. Phone: bottom bar reads Home, Config, Keys, Activity, More. The menu icon opens the More sheet.
3. Tap the project chip, switch environment; on Production the amber PROD band sits above the app bar.
4. Overview: status line reads "All systems operational" (or the worst state) with the refresh time and `GMT+2 (Africa/Khartoum)`.
5. Keys: Create key, then Rotate key and Revoke key from the three-dots menu; Revoke shows a red button and, on Production, asks you to type `project/env`.
6. Force an error (stop the API on 8788): the message says what happened and how to fix it, with a small `code HTTP status` chip that copies on tap, and a Retry button.
7. Create an app named with Arabic text, for example `تطبيق Test 1`: it reads correctly in the table, the header chip and the dialogs.
8. Project settings: Save changes stays enabled and says "No changes" until you edit a field.
9. Activity: tap a time to see the absolute time and the ISO-8601 value.
10. At 360px: no sideways scroll on Overview, Keys, Config, Authentication; the row menu opens inside the screen.

## Round 6: first-run guidance and Licenses

- Empty install: `/welcome` shows a three-step guide with "Create your first project".
- Overview checklist deep-links: Register app (`intent=register`), Create key (`intent=issue`), Issue license (`licenses?intent=issue`, shown when Licenses is on).
- Licenses: "Set up licenses" guide (4 steps with status, then Dart code from `sdk/dart`: `CloudLicenses`, `check()`, `redeem(code)`), radio cards for Device / Account / Account + Device, 30/90/365 day shortcuts, empty state, status chip in detail, one-time code text in the secret dialog.
- Live field messages (`idProblem`, `featureProblem`, `versionProblem`, `scopeProblem` in `api.ts`): Project ID, Environment ID, App ID, Config key, fingerprint, digest, custom feature.
- Toast live region stays mounted; danger toasts use `role="alert"`.
- Not checked in a browser: layout at 360px, focus order, the `:has()` selector for radio cards.

## Round 7: Firebase console look, dark theme

Checked by reading CSS and the SSR output only. Nothing was opened in a browser, so every visual claim below is from the stylesheet, not from a screen.

- Tokens: Firebase (Material 3) light palette and a dark palette in `style.css`; the same names as before, plus `--outline`, `--surface-3`, `--faint`, `--amber*`, `--on-*`, `--hover`, `--press`, snackbar and shadow tokens. See `docs/UI-SYSTEM.md`.
- `src/firebase.css` (new, loaded last) restyles the shell, buttons, fields, tables, chips, banners, dialogs, toast, empty states and the phone navigation bar without touching page markup.
- Fonts: stack `Google Sans, Roboto, Segoe UI, system-ui`; Roboto 400 and 500 (latin) bundled from the new dev dependency `@fontsource/roboto` (about 44 kB of woff2 in the build, plus woff fallbacks). Google Sans is proprietary and is not shipped, so a machine without it shows Roboto.
- Icons: `Icon.vue` and `NavIcon.vue` use Material path data (filled, 24px grid). The `box` icon and the Illustration are hand drawn. A harness check keeps every path inside the 24px grid; it cannot tell whether a shape looks right.
- Theme: System, Light, Dark in the account menu (`src/theme.ts`, key `cloud.theme`).
- Shell markup changes: avatar in the account menu, separator arrow and Help icon in the top bar, `tab-ind` wrapper in the phone tabs, `scrolled` class on the top stack (shadow once scrolled).
- Not done, on purpose: floating labels (labels stay above fields so existing markup is untouched), a collapsible 72px nav rail (needs label markup), exact Google Sans.
- Harness: `node test/ui/run.mjs` now also checks the theme switch, `setTheme` storage, that every `var(--x)` is defined, that both dark blocks carry every token, that no colour literal exists outside `:root`, and icon geometry. Each check was proven by a negative run.

### Owner phone checklist (Round 7), on port 8787

Open the console at 360px wide (phone) and again on a desktop window, once in light and once in dark (account menu, avatar, Theme).

1. App bar: white (dark: near black) with a thin bottom line. Phone: menu icon, project name with its small env chip and a down arrow, search icon, refresh, round avatar with "O". Desktop: yellow-orange "EC" mark and "Elmahdi Cloud", a right-pointing arrow, then the project and chip, a rounded grey search field, help, refresh, avatar.
2. Production: the amber PROD band above the bar and the chip reads Production in amber; Test is blue; Dev is grey.
3. Scroll any long page: a faint shadow appears under the app bar.
4. Left navigation (desktop): 256px wide, rows 40px, the current page highlighted in light blue with a rounded right end, small grey captions "Build", "Engage", "Manage", Material style icons.
5. Phone bottom bar: 80px tall, the active tab has a pill behind its icon, labels under the icons, the toast appears above the bar.
6. Page title is large and regular weight, description in grey, the main action is a filled blue pill on the right; tabs have a blue underline with rounded top corners.
7. Tables: header on light grey, rows about 52px, thin dividers, hover tint. At 360px they turn into stacked cards with no sideways scroll.
8. Forms: open Create key or New project: labels above fields, fields 56px tall with a 4px radius; focus turns the border blue and thicker; an invalid field turns red with its helper text.
9. Dialogs: very rounded on desktop with Cancel and the main action as text buttons on the right; on the phone they slide up as a bottom sheet with a small handle on top. Danger dialogs keep a filled red confirm button.
10. An empty list (a new project with no keys): a 120px outline picture, a title, one sentence and one filled button.
11. Dark: no white patches, text readable on cards, chips, banners and the code boxes; check Overview, Keys, Licenses and a dialog.
12. Theme choice survives a reload; System follows the phone setting.
13. Compare against firebase.google.com: tell me what still looks different (spacing, icon shapes, colours) with a screenshot.


# Round 8: UX review

Full findings, severity and skipped ideas are in `docs/UX-REVIEW.md`. Checked by reading CSS and SSR text (`node test/ui/text.mjs <page>`), never in a browser. `node test/ui/run.mjs`: 2911 checks, 0 failures; `vue-tsc` clean; build ok.

What changed: Overview attention list adds unread feedback, failed push, expiring licenses; license setup step reads a real count; Undo on the Trash toast (`inform(msg,tone,{label,run})`, additive in `api.ts`); Copied toasts; offline banner; page scroll lock behind dialogs; wrong password cleared and refocused; one-time code cleared after a failed sign-in; store_missing and schema_outdated name the SQL file or ALTER and where to run it (Plesk, Databases, phpMyAdmin); Trash tab shows the ALTER in a copy box; Revoke/Rotate/Restore dialogs state consequences; Copy buttons back in phone table cards; "Showing x to y" on Licenses and Analytics; shortcuts in Help.

## Owner phone checklist (Round 8)

1. Sign in with a wrong code: the code field empties, the password stays, the error shows.
2. Overview with an app that has `feedback.write`: unread tickets appear under Needs attention and open Feedback.
3. Settings, Move environment to Trash on a throwaway env: toast shows Undo for about 8 seconds; tap it and the env returns.
4. Keys: open Revoke and Rotate; read the consequence line. In a danger dialog type a wrong password: field clears and gets focus.
5. Open any sheet and try to scroll the page behind it: it must not move.
6. Keys or Activity table at 360px: the Copy button is visible in each card and a "Copied to clipboard." toast appears.
7. Switch the phone to airplane mode: the "You are offline" banner appears; switch back: "Back online" toast and data refreshes.
8. Activity, Backups: press Restore on a backup; the dialog names its date. With the environment running, Restore is disabled with a hover title.
9. Help (question mark): shortcuts and environment tips are listed.
10. Dark theme: look at the Undo toast text and the copy box in Settings, Trash (only when `schema_outdated`).
