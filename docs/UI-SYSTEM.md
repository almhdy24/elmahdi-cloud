# Console design system (v4: English, LTR, neutral)

The console is English and left-to-right, in the spirit of the Google Cloud and Firebase consoles. This file replaces the earlier Arabic glossary and the warm-paper palette. Arabic still appears, but only as **user data** (app names, notices, documents, emails) and in the Tajawal fallback font.

## Tokens (v5: Firebase console, Material 3)

All tokens live in `panel.almhdy24.com/src/style.css` (`:root`, then `:root[data-theme=dark]` and the same set under `@media (prefers-color-scheme: dark)` for `:root:not([data-theme=light])`). Spacing and extras are in `src/ui.css`. The Firebase look itself is `src/firebase.css`, loaded last. Old token names are kept and mapped, so page CSS did not change. Components use tokens only: the harness fails on any hex or rgb colour outside a `:root` block and on any `var(--x)` that is never defined.

| Token | Light | Dark | Firebase role |
|---|---|---|---|
| `--bg` / `--surface` | `#FFFFFF` / `#FFFFFF` | `#131314` / `#1E1F20` | page / card, dialog, menu |
| `--surface-2` / `--surface-3` | `#F8F9FA` / `#F1F3F4` | `#282A2C` / `#333537` | hover, table header / chips, search field |
| `--text` / `--muted` / `--faint` | `#1F1F1F` / `#444746` / `#747775` | `#E3E3E3` / `#C4C7C5` / `#8E918F` | on-surface, on-surface-variant, hints |
| `--line` / `--outline` | `#DADCE0` / `#C4C7C5` | `#444746` / `#444746` | dividers / card outline |
| `--border` | `#747775` | `#8E918F` | control edges (3:1 contrast) |
| `--accent` family | `#0B57D0`, strong `#0842A0`, soft `#D3E3FD`, ink `#041E49`, `--on-accent` `#FFFFFF` | `#A8C7FA`, strong `#D3E3FD`, soft `#0842A0`, ink `#D3E3FD`, on `#062E6F` | primary, hover, primary container |
| `--amber` / `-soft` / `-ink` | `#FFA000` / `#FFECB3` / `#4E3500` | `#FFB300` / `#5C4300` / `#FFE08A` | logo mark, PROD chip and band |
| `--danger` / `-soft` / `-ink` | `#B3261E` / `#F9DEDC` / `#410E0B` | `#F2B8B5` / `#8C1D18` / `#F9DEDC` | error |
| `--ok` / `-soft` / `-ink` | `#146C2E` / `#C4EED0` / `#072711` | `#6DD58C` / `#0F5223` / `#C4EED0` | success |
| `--warn-soft` / `-ink` | `#FEF7E0` / `#4E3500` | `#4A3A00` / `#FFE08A` | warning container |
| `--hover` / `--press` | primary at 8% / 12% | primary at 8% / 12% | state layers |
| `--scrim`, `--snack-bg` | `#00000052`, `#313033` | `#00000099`, `#E3E3E3` | dialog scrim, snackbar |
| Radii | `--radius-card` 8, `--radius-control` 4, `--radius-pill` 20, `--radius-dialog` 28 | same | cards, fields, buttons and chips, dialogs |
| Elevation | flat; `--shadow-menu` on menus, `--shadow-dialog` on dialogs, `--shadow-bar` on the top bar once the page is scrolled | | |
| Type | `"Google Sans", "Google Sans Text", Roboto, "Segoe UI", system-ui`; Roboto 400 and 500 (latin) is bundled from `@fontsource/roboto` (dev dependency, no runtime dependency) | | Google Sans is proprietary and is not shipped |
| Sizes | title 24/32 weight 400; section 16/24 weight 500; body 14/20; table 13; caption 12; letter-spacing 0, buttons 0.25px | | |
| Mono | JetBrains Mono, Roboto Mono, ui-monospace, Menlo, Consolas at 12.5px | | IDs, keys, hashes, versions, scopes, endpoints, timestamps |
| Focus | 2px accent ring with 2px offset; fields get a 2px primary border | | |

Environment chips: `prod` amber, `test` blue, `dev` grey. The PROD band is amber with an icon and sits above the app bar.

### Theme switch

`src/theme.ts` exports `theme`, `setTheme('system'|'light'|'dark')` and `applyTheme()`. The choice is stored in `localStorage` key `cloud.theme` (inside try/catch; "System" removes the key) and set as `data-theme` on `<html>`; System removes the attribute so `prefers-color-scheme` decides. `main.ts` applies it before mount. The control is the Theme segmented control in the account menu (top right avatar). `color-scheme` follows the theme so native controls and scrollbars match.

### Firebase mapping

| Firebase console | Here |
|---|---|
| Top bar 56px, product mark, project breadcrumb with env chip and dropdown, search, help, refresh, avatar | `header.appbar` in `Shell.vue`; the chip is `.env` (Production amber, Test blue, Dev grey) |
| Left nav 256px, 40px rows, pill-end active highlight in the primary container, group captions | `aside nav` (Build, Engage, Manage), `NavIcon.vue` |
| Page title 24px regular, grey description, filled pill primary action, outlined pill secondary, text tertiary | `.page-head`, `button.primary`, `button`, `.ui-btn-quiet` |
| Tabs 48px with a 3px indicator and rounded top corners | `.tabs a[aria-current=page]::after` |
| Cards 1px outline, 8px radius; tables 48px header, 52px rows | `.ui-card`, `.scroll` (36px rows in compact density) |
| Outlined fields 56px, 4px radius, 2px primary border on focus | `label input`, `.ui-field` (label sits above the field, not floating) |
| Dialogs 28px radius, text actions right-aligned; bottom sheets on phones | `Dialog.vue` + `firebase.css` (drag handle is a CSS pseudo-element) |
| Snackbar bottom-left, dark | `Toast.vue`, `#notice` (above the tab bar on phones) |
| Navigation bar 80px with a 64x32 active indicator | `.phone-tabs`, `.tab-ind` |
| Material Symbols icons | `ui/Icon.vue`, `NavIcon.vue` (24px grid, filled path data, `aria-hidden`) |
| Empty state: 120px illustration, 20px title, one filled button | `ui/Illustration.vue` in `EmptyState` and `Grid` |

## Rules

- Logical CSS only (`inline-start`, `margin-inline-*`, `inline-size`). No physical left/right, even though the layout is LTR.
- Touch targets 48px on phones (44px for icon buttons in the app bar). Visible focus ring.
- Status is never colour alone: chips have a dot and a word, banners have an icon, `Meter` prints a word.
- Motion only in spinner, skeleton and refresh bar; all stop under `prefers-reduced-motion`.
- No emoji. Icons come from `ui/Icon.vue` and `NavIcon.vue` (Material path data, filled, `currentColor`).
- Colours are tokens only; hex and rgb values live in the `:root` blocks of `style.css` and nowhere else.
- User-generated text renders in `<bdi>`, `dir="auto"` inputs, or a table cell (the Grid wraps cells in `<bdi>`), so Arabic and mixed strings keep their own direction. `.user-text` / `[dir=auto]` set `unicode-bidi: plaintext`.
- Tajawal is declared with a `unicode-range` limited to Arabic blocks, so Latin text never uses it.
- No Arabic characters in `src/` at all. The SSR harness scans for them.

## Layout

- Top app bar, 56px: menu button (phones), logo and name, project breadcrumb (name, env chip, arrow), search (Ctrl/Cmd+K), help, refresh, account avatar with the theme switch. The PROD band stacks above it (`.topstack`).
- Desktop at 1024px and up: left navigation 256px, groups Build (Authentication, Database, Storage, Remote Config, Licenses), Engage (Notifications, Email, Analytics), Manage (Apps, API keys, Providers, Activity and backups, Usage and disk, Project settings), Overview on top. Content max width 1200 with 24px padding (16px on phones). Below 1024px: Material 3 navigation bar, 80px (Home, Config, Keys, Activity, More) and a More sheet.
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
| `Toast` | Mounted once in `Shell.vue`. Call `inform('Key revoked.', 'ok' | 'danger')`; say what changed. A third argument `{label:'Undo',run}` adds an action button and keeps the toast 8 s. |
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
