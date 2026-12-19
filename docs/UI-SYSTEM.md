# Console design system (v4: English, LTR, neutral)

The console is English and left-to-right, in the spirit of the Google Cloud and Firebase consoles. This file replaces the earlier Arabic glossary and the warm-paper palette. Arabic still appears, but only as **user data** (app names, notices, documents, emails) and in the Tajawal fallback font.

## Tokens

All tokens live in `panel.almhdy24.com/src/style.css` (`:root`); spacing, radii and extras in `src/ui.css`. The old token names are kept and mapped, so no page changed its CSS.

| Token | Value | Notes |
|---|---|---|
| `--bg` / `--surface` / `--surface-2` | `#F8F9FA` / `#FFFFFF` / `#F1F3F4` | |
| `--line` / `--border` | `#DADCE0` / `#9AA0A6` | `--border` is for control edges (3:1 against white); `--line` for dividers |
| `--text` / `--muted` | `#202124` / `#5F6368` | |
| `--accent` family | `#1A73E8`, hover `#1765CC`, soft `#E8F0FE`, ink `#174EA6`, focus = accent | One family. `--brand`, `--info*`, `--focus` point at it. Swap these five to re-theme. |
| `--ok` / soft | `#1E8E3E` / `#E6F4EA` | text `#137333` |
| `--warn` / soft / line | `#B06000` / `#FEF7E0` / `#F9AB00` | |
| `--danger` / soft / ink | `#D93025` / `#FCE8E6` / `#A50E0E` | |
| Radii | 8px cards and controls, full for chips and avatars | `--radius-card`, `--radius-control` |
| Elevation | borders by default; `--shadow-menu` only on menus, sheets and dialogs | `--elev` is `none` |
| Type | Inter, Roboto, system-ui at 14px; 13px tables; 20px page titles; weight 500 for headings, labels and buttons | no installs, system fonts only |
| Mono | JetBrains Mono, Roboto Mono, ui-monospace, Menlo, Consolas at 12.5px | IDs, keys, hashes, versions, scopes, endpoints, timestamps |
| Focus | 2px accent ring, 2px offset | |

Environment chips: `prod` amber, `test` blue, `dev` grey. The PROD band is amber with an icon and sits above the app bar. Dark theme: not built (the tokens make it a single block later).

## Rules

- Logical CSS only (`inline-start`, `margin-inline-*`, `inline-size`). No physical left/right, even though the layout is LTR.
- Touch targets 44px on phones. Visible focus ring.
- Status is never colour alone: chips have a dot and a word, banners have an icon, `Meter` prints a word.
- Motion only in spinner, skeleton and refresh bar; all stop under `prefers-reduced-motion`.
- No emoji. Icons come from `ui/Icon.vue` and `NavIcon.vue` (outline, one stroke).
- User-generated text renders in `<bdi>`, `dir="auto"` inputs, or a table cell (the Grid wraps cells in `<bdi>`), so Arabic and mixed strings keep their own direction. `.user-text` / `[dir=auto]` set `unicode-bidi: plaintext`.
- Tajawal is declared with a `unicode-range` limited to Arabic blocks, so Latin text never uses it.
- No Arabic characters in `src/` at all. The SSR harness scans for them.

## Layout

- Top app bar, 56px: menu button (phones), logo and name, `project / env` picker, search (Ctrl/Cmd+K), refresh, help, account menu. The PROD band stacks above it (`.topstack`).
- Desktop at 1024px and up: left navigation 256px, groups Build (Authentication, Database, Storage, Remote Config, Licenses), Engage (Notifications, Email, Analytics), Manage (Apps, API keys, Providers, Activity and backups, Usage and disk, Project settings), Overview on top. Content max width 1280. Below 1024px: bottom tab bar (Home, Config, Keys, Activity, More) and a More sheet.
- Page anatomy (`Shell.vue`): breadcrumb, H1, one-line description, "Learn how it works" collapsible, primary action at the end of the toolbar, underlined tabs, toolbar, content. Text comes from `pageInfo` and `sectionTabs` in `labels.ts`.
- Tables (`Grid.vue`): sticky header, 48px rows (36px compact), hover row, status chips (dot plus word), monospace ID columns with a copy button on hover, a three-dots row menu (`inline` prop keeps actions visible), empty state with one action. Under 630px rows become two-line cards.
- Forms: label above the field, helper text below, grouped sections, sticky action bar in dialogs. Primary buttons stay enabled and show "No changes" inline when nothing differs; every other disabled control says why in `title` or nearby text.

## Content style guide

Voice: Google-like. Plain, direct, sentence case.

- Terse. No exclamation marks, no "please", no emoji, no marketing.
- Buttons start with a verb and name the object: "Create key", "Revoke license", "Restore backup", "Rotate key", "Log out everywhere", "Delete file permanently", "Pause environment".
- Errors say what happened and how to fix it. The raw code and HTTP status follow as a small copyable monospace chip (`ErrorChip.vue`). Unknown codes get a generic line plus the chip. Messages live in `messages.ts` (one map, "cause. fix.").
- Empty states say what the thing is plus one action: "No keys yet. Create a key to connect your app."
- State the consequence before a destructive action (Dialog `description`). Danger tone and typed confirmation (prod only) rules are unchanged.
- Quantities: "0 B of 20 MiB", "No limit" (limit 0 or missing), "Not allowed (limit is 0)" for server quotas where zero blocks. Numbers group with commas: 50,000.
- Times: local time with the zone, `GMT+2 (Africa/Khartoum)`. Relative ("5 min ago") with the absolute time on hover or tap, and ISO-8601 in copyable details and the audit log.
- Identifiers, scopes, paths, SDK method names and error codes are monospace (`<code>`, `.mono`) and named exactly.

### Terms

| Use | Not |
|---|---|
| Overview, Authentication, Database, Storage, Remote Config, Licenses, Notifications, Email, Analytics, AI Gateway | translated or abbreviated names |
| Apps, Providers, API keys, Activity and backups, Usage and disk, Project settings | "Settings", "Security", "Recovery" as page names |
| project, environment (Production, Test, Dev), app | workspace, stage |
| key (public `ecp_`, server `ecs_`), scope, license, backup, restore, rotate, revoke, publish, draft, roll back | token for an API key, "undo" |
| SDK, API, endpoint, fingerprint, idempotency, rate limit, R2, Local | |
| Android, iOS, Web | |
| Sign in, Sign out, Log out everywhere | Login, Logout |

All repeated words (service names, scope hints, platforms, statuses, toasts, audit wording, page descriptions) live in `src/labels.ts`. Do not retype them in a page.

## Primitives

| Component | Use |
|---|---|
| `Button` | `variant` default / primary / danger / quiet; `loading` + `loadingLabel` disables and shows a spinner. |
| `Badge` | `tone` ok / warn / danger / info / neutral. |
| `Card` | Surface with optional `title` and `tone`. |
| `Field` | Label, one control in the slot, `hint`, `error` (announced with `role=alert`). |
| `EmptyState` | `title`, `text`, slot for the next action. Every empty list offers one. |
| `Skeleton` | Replaces the word "loading". |
| `InlineBanner` | `tone` info / warn / danger / ok; `action` slot for a button. |
| `Toast` | Mounted once in `Shell.vue`. Call `inform('Key revoked.', 'ok' | 'danger')`; say what changed. |
| `SegmentedControl` | `v-model`, `options`, `label`. For 2 to 4 exclusive choices. |
| `Sheet` | Bottom sheet on phones, centred on desktop, for pickers and lists. Use `Dialog` for anything that submits. |
| `CodeSnippet` | Language label and copy button for SDK quickstarts, endpoints and webhook URLs. |
| `ErrorChip` | Copyable `code` plus `HTTP status`, shown wherever an error appears. |
| `Icon` | `name` from the set in the file. |

## Helpers (additive, never renamed)

- `src/labels.ts`: `svc`, `titles`, `envNames`, `platforms`, `states`, `scopeInfo`, `done`, `actions`, `pageInfo`, `sectionTabs`.
- `src/format.ts` (pure, safe in the SSR test): `formatQty`, `qtyBytes`, `pctOf`, `BLOCKED`, `num`, `relTime`.
- `api.ts`: `normalizeView()`, `parseList()`, `friendly()` (only `UiError` messages reach the screen), `errorCode` and `errorStatus` for the chip, `date()` / `clock()` / `isoTime()` / `tzLabel`.
- Density: `density` / `setDensity`, `html[data-density=compact]` in `ui.css`.
- Test: `node test/ui/run.mjs` renders every page against `test/ui/fixtures/*.json`, hostile mutations, and Arabic or mixed user data. It fails on Arabic chrome, on user text outside a direction-aware element, on `undefined`/`NaN`/`[object`, and on Arabic characters in `src/`.
