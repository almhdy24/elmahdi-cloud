# UI handoff (branch `ui-polish`, from 6fbd928)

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
