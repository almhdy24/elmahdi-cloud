# UI/UX redesign: spec for Codex

Scope: `panel.almhdy24.com/src`. Goal: a safe, clear owner console that works well on a phone.
Order matters. Phases 1 and 2 remove real risk and must land first. Each phase ends with `npm run check && npm run build`, a commit, and a row update in `docs/HANDOFF.md`. If budget runs short, stop cleanly after any phase.

A visual concept exists (desktop overview, phone overview, danger dialog, one-time key dialog). Its tokens are in section "Design tokens". Match the structure and tokens, not pixel details.

Constraints: no new runtime dependencies. Keep `Dialog`, `Grid`, `Scopes` and `api.ts` backward compatible (see `AGENTS.md` rule 4). Seven pages were not reviewed by the designer (Ai, Analytics, Apps, Config, Database, Email, Keys): apply the same rules to them by grepping, and keep their behaviour unchanged.

---

## Phase 1: stop dangerous things looking ordinary

### 1.1 Dialog: tone, honest confirm labels, typed confirmation

Today `Dialog.vue` renders `confirm || 'حفظ'` on a green `.primary` button, so "delete file permanently", "revoke license" and "log out everywhere" all say "Save" on a green button.

Additive props on `Dialog.vue`:

| Prop | Type | Behaviour |
|---|---|---|
| `tone` | `'default' \| 'danger'` | `danger` renders the confirm button solid red (`--danger`), adds a 5px red top border to the dialog. |
| `typed` | `string` | Shows "اكتب `<typed>` للتأكيد" with an input (`dir=ltr`, `autocomplete=off`). Confirm stays disabled until it matches exactly (case-sensitive, trimmed). |
| `description` | `string` | Short consequence text under the title (what will happen, in plain Arabic). |

Rules:
- When `tone === 'danger'` the `confirm` label is mandatory. Make it a dev-time `console.warn` if missing and fall back to the title's verb, never to "حفظ".
- Confirm buttons use a specific verb (table below). "حفظ" stays only for plain saves.
- Add `export const typedFor = () => ctx.project + '/' + ctx.env` and `export const isProd = computed(() => ctx.env === 'prod')` to `api.ts`.
- **Typed confirmation applies only when `isProd`** and only to tier-3 actions: restore a backup, revoke or rotate an API key, pause an environment, remove a service that holds data, delete a collection. Password re-entry stays where it already exists.
- Do not add confirmation to harmless or reversible actions. Remove the logout confirmation in `Shell.vue` (single click logs out). Keep it for "log out of all devices".

Call-site labels (English). Apply to every `<Dialog` that has `:submit`; grep for any not listed and choose a verb the same way.

| Where | Confirm label | Tone |
|---|---|---|
| Authentication: enable / suspend user | Enable user / Suspend user | default |
| Authentication: end user sessions | End sessions | default |
| Storage: delete file | Delete file permanently | danger |
| Activity and backups: create backup | Create backup | default, description says the last 3 are kept |
| Activity and backups: restore | Restore backup | danger + typed (prod) + password + digest |
| Activity and backups: end one session | End session | default |
| Activity and backups: log out everywhere | Log out everywhere | danger |
| Licenses: issue / code / extend | Issue license / Issue code / Extend license | default |
| Licenses: release device / cancel code | Release device / Cancel code | default |
| Licenses: revoke | Revoke license | danger |
| Licenses: policy | Save policy | default |
| Notifications: publish / withdraw | Publish / Withdraw message | default |
| Providers: save | Save provider | default |
| Project settings: save | Save changes (stays enabled; "No changes" is shown inline) | default |
| Project settings: pause / resume | Pause environment / Resume environment | danger when pausing, typed in prod |
| Shell: create project / environment | Create project / Add environment | default |
| API keys: create / rotate / revoke | Create key / Rotate key / Revoke key | rotate and revoke are danger, typed in prod |
| Remote Config: publish / rollback | Publish / Roll back to N | default |
| Apps, Database, Email, AI Gateway | pick by the same rule: a verb plus the object | anything irreversible is danger |

### 1.2 One-time secret dialog

Replace the inline secret `Dialog` in `Shell.vue` with a new `components/SecretDialog.vue`:

- Cannot be closed by Esc, backdrop or the close button until the checkbox "نسخت المفتاح وحفظته في مكان آمن" is ticked. Handle the native `cancel` event with `preventDefault()` and do nothing until acknowledged.
- "نسخ المفتاح" button: wrap `navigator.clipboard.writeText` in try/catch. On failure select the text in the textarea and show "تعذّر النسخ تلقائياً، انسخ النص المحدد".
- Show what the secret is, when `api.ts` knows it: kind (public or server), scopes, environment chip. Extend `change()` additively to store `secretMeta` from the response if the server provides it; do not change the server just for this.
- A short note under a public key: "يمكن تضمين هذا المفتاح في التطبيق. لا تضع مفاتيح الخادم (ecs_) داخل أي تطبيق أبداً."
- Restore digest (`r.digest`) is not secret: show it with a copy button and keep it visible on the Recovery screen next to the backup so it does not have to be saved elsewhere to be usable. The owner may still store a copy.
- Clear `secret` and `secretMeta` on close and on route change (keep the existing `clear()` behaviour).

### 1.3 Settings: danger zone and diff-aware confirm

`Settings.vue` currently has "تشغيل Environment" and "السماح بإنشاء حسابات جديدة" as plain checkboxes among normal fields, and one generic confirm for every save.

- Keep name, description, services and quota in the main form.
- Move **pause/resume environment** and **open registration** into a "منطقة الخطر" section as explicit buttons with a consequence line ("التطبيقات لن تستطيع الوصول", "أي بريد موثّق يستطيع إنشاء حساب").
- Pausing in prod: `tone="danger"` with `typed`.
- The save dialog shows a list of what actually changed (before/after). If only name/description changed, save without a confirm dialog.
- Keep the existing warning when disabling Authentication ends user sessions; add a similar one when disabling a service that holds data.

### 1.4 Environment identity

- `#env` chip and every env mention get a colour by environment: `prod` warn palette, `test` info palette, any other neutral.
- In `Shell.vue`, when `ctx.env === 'prod'` render a full-width band above everything: `PROD` badge + "أنت في بيئة الإنتاج. أي تغيير هنا يصل إلى مستخدمي التطبيقات الفعليين." (`role="status"`).
- Paused environments show a red inline banner on every page: "البيئة متوقفة. التطبيقات لا تستطيع الوصول."

Acceptance for phase 1: no destructive dialog shows "حفظ"; Esc cannot lose a secret; prod is visually unmistakable; `npm run build` passes; grep shows every `<Dialog` with `:submit` has a deliberate label.

---

## Phase 2: context, state and sessions

### 2.1 Context in the URL

Today `ctx.project/env/target` live only in memory, so a reload can land in another environment.

- Routes become `#/p/:project/:env/:section` (hash history stays; no server rewrite rules needed). The app scope goes in the query: `?app=<slug>`.
- Validate `project` and `env` against `^[a-z][a-z0-9-]{1,39}$`; invalid, redirect to `/overview`.
- `beforeEach` sets `ctx.project/env/target` from the route, then `refresh()` (already there). `choose()` becomes `router.push` with the same params. Keep the exported name and signature so unreviewed pages still work.
- Remember the last context in `localStorage['cloud.last'] = {project, env}` (non-sensitive). Legacy `#/<section>` redirects to the last context, or to the server default if none.
- Add `link(section, extraQuery?)` to `api.ts` returning a route location, and replace every hard-coded `RouterLink to="/settings"` style link in pages (grep `RouterLink` and `router.push`/`router.replace`). Keep `Login`'s `?to=` working.

### 2.2 Stale-while-revalidate

Today `Shell.vue` renders `<p v-if="loading">` before the page, so every mutation unmounts the page and shows "جارٍ التحميل…". Search text, scroll position and filters are lost after each action.

- Split state: `loading` = no `view` yet (first load or project/env change), `refreshing` = a reload with data on screen. Keep exporting `loading` with its current meaning for unreviewed pages.
- While `refreshing`, keep the page mounted and show a 3px indeterminate bar at the top of `main`. Disable only the controls that call `busy`.
- Pages that copy view data into local state at setup time must re-sync when the data changes: `Settings.vue` (`const f = ref({...project})`), `Providers.vue` (`rows` computed once), `Licenses.vue` (`user`), `Overview.vue`. Convert to `computed`, or `watch` on `p.value.version` and re-initialise only if the form is not dirty. Check the unreviewed pages for the same pattern (`const x = ref(p.value...)`, non-computed `.map` at setup).
- Keep the `epoch` guard against out-of-order responses.

### 2.3 Expired session without losing work

`request()` calls `clear()` on 401, which wipes `view` and every open form.

- On 401 set `sessionLost = true` and keep `view` and page state. Shell shows a re-login dialog (password and 6-digit code, same fields as `Login.vue`). On success, set `sessionLost = false`; the user resubmits their action. If they cancel, call `clear()`.
- `Login.vue` page behaviour is unchanged.

### 2.4 Smaller state fixes

- `Dialog.vue` and the page both show the same `error`. Dialogs show it inline; the page banner is hidden while a dialog is open.
- Unknown error codes: show "تعذر تنفيذ الطلب" and the code in small `dir=ltr` text, never the bare code.
- `navigator.clipboard` callers: try/catch everywhere.

Acceptance for phase 2: reload keeps project/env; a deep link to `#/p/waraqatak/test/config` works; after disabling a user the search box text and scroll position are preserved; letting the session expire with a dialog open keeps the dialog's fields.

---

## Phase 3: visual system and shell

Create CSS variables in `style.css` (`:root`) and migrate hard-coded colours to them. Keep Tajawal local fonts; add `font-display: swap`.

### Design tokens

| Token | Value | Use |
|---|---|---|
| `--bg` | `#F3F6F7` | page background |
| `--surface` | `#FFFFFF` | cards, sidebar, dialogs |
| `--line` | `#DCE2E6` | borders |
| `--text` | `#172430` | body |
| `--muted` | `#4A5B69` | secondary text (>= 4.5:1 on surface) |
| `--accent` / `--accent-strong` | `#006B5B` / `#005449` | primary buttons, links |
| `--accent-soft` / `--accent-ink` | `#E2F1ED` / `#00473B` | active nav, selected |
| `--navy` | `#173447` | brand mark, badges |
| `--danger` / `--danger-soft` / `--danger-ink` | `#B3261E` / `#FDECEA` / `#5C1410` | destructive |
| `--warn` / `--warn-soft` / `--warn-ink` | `#B45309` / `#FFF1D6` / `#7A3E00` | prod band, warnings |
| `--info-soft` / `--info-ink` | `#E3EEF8` / `#0B4A75` | test env chip, info |
| `--ok` | `#1B6E4B` | healthy |
| `--focus` | `#1886CC` | 3px focus ring |

Radii 8 (controls), 10-14 (cards, dialogs). Body 16px/1.55. Status is never colour-only: always text too.

### Shell changes

- **Scope bar** at the top of `main`: `Project / <env chip> / <app scope>`. The app scope (today a `<select>` next to the `<h1>` on some pages) moves here and is visible on every page that uses it. Keep the `targetArea` logic.
- **Sidebar**: project card with a **test | prod** segmented switch (other envs in a menu), then groups. Remove the section search box (16 items do not need it) together with the `filter` logic in `Shell.vue`.
- Sidebar groups: (none) Overview; البناء: config, auth, database, storage, licenses; التفاعل: notifications, email, analytics, ai; الإدارة: apps, keys, providers, activity, usage, settings.
- Header: replace the static "المالك" label with: last refreshed time, a refresh button, and the owner session menu (log out).
- Accessibility: skip link ("تخطَّ إلى المحتوى"), `aria-label` on `<nav>`, `<main id="page">`, move focus to the page `<h1>` after navigation, `aria-live` stays on the toast, minimum 44px touch targets at `max-width: 820px`.
- Replace physical properties (`right`, `margin-right`, `border-left`) with logical ones in new and touched rules.
- Optional: `@media (prefers-color-scheme: dark)` variable overrides. Only if time remains.

---

## Phase 4: Overview becomes a status page

Remove the pinned shortcuts (`localStorage` pins and the "تخصيص الاختصارات" dialog; it duplicates the sidebar and its Cancel does not revert).

New `Overview.vue`:

1. **يحتاج انتباهك** card. Rows built from rules below; each row has severity (تنبيه / معلومة / حرج), a title, one line of explanation, and one action button that routes to the right page. Hide the card when empty and show "لا شيء يحتاج انتباهك".
2. **KPI cards** (grid, `auto-fit` min 210px): requests today vs the app quota (`apps[].daily`, `usage` rows with metric `requests`), errors, local storage used vs `p.quota`, estimated AI cost. Each has a progress bar with `role="progressbar"` and a status word. Bar turns warn colour at 80%, danger at 95%.
3. **آخر النشاط** list from `data.audit` as sentences (see `describeAction` in 6.3), newest first, max 8, "كل السجل" link.
4. **الخدمات** list: each service with an on/off state and one detail (config: published revision; database: collection count; storage: percent used).
5. Quick action buttons: نشر إعدادات, إصدار مفتاح, نشر رسالة (only if the service is on).

Attention rules (all computed client-side from the existing `View`):

| Condition | Severity | Row |
|---|---|---|
| `!data.backup` | تنبيه | لا توجد نسخة احتياطية لهذه البيئة |
| backup older than 7 days | تنبيه | النسخة الاحتياطية قديمة |
| `data.used / (p.quota * 1048576) >= 0.8` | تنبيه (>= .95 حرج) | التخزين المحلي وصل إلى N% |
| `!p.enabled` | حرج | البيئة متوقفة |
| `p.registration && service('auth')` | معلومة | التسجيل مفتوح |
| `p.draft` differs from `data.published` | معلومة | مسودة إعدادات غير منشورة |
| disk budget thresholds (see `DISK-USAGE.md`) | تنبيه / حرج | المساحة الكلية وصلت إلى N% |

Use `\u2066 ... \u2069` (LRI/PDI) around mixed-direction fragments like `32 MiB` so units do not render reversed in RTL text.

---

## Phase 5: phone-first shell (max-width 820px)

- Replace the hamburger drawer with a **bottom tab bar**: Overview, Config, Keys, Activity, More. `More` opens a sheet listing every other section. Tabs are real `<a>`/RouterLink, >= 56px tall, with `aria-current="page"`.
- The header shows `Project [env chip] ▾`; tapping opens a sheet to switch project, environment and app scope (this replaces the select that lives inside the drawer).
- Dialogs become bottom sheets on phones (full width, max-height `90dvh`, sticky action bar already exists; use `dvh` so the keyboard does not hide the buttons).
- Tables keep the existing table-to-cards CSS (`data-label`).
- The prod band stays visible, slimmer (single line).

---

## Phase 6: page polish

6.1 **Create project/environment dialog** (`Shell.vue`): environment is a select (`test`, `dev`, `prod`, custom), **default `test`**, never `prod`. Project ID auto-slugs from the Latin part of the name, validates live against the slug regex, and shows the error under the field. Add `pattern`/`maxlength`.

6.2 **Scopes.vue** (additive): optional `presets` prop (array of `{label, scopes}`) rendered as chips above the checkboxes, and optional `descriptions` map shown under each scope. Defaults when omitted keep today's look. Provide presets for public keys ("إعدادات فقط" = `config.read`; "تطبيق مع حسابات" = config.read + auth.start + documents.read/write + files.read/write) and server keys.

6.3 **Activity**: one place for "what happened". Add `pages/Activity.vue` at route `activity` ("النشاط والنسخ"): the audit feed (once), then tabs "الجلسات" (move the sessions grid out of `Security.vue`) and "النسخ" (the backup/restore block out of `Resources.vue`). Keep routes `security` and `recovery` as redirects to the matching tab so links and unreviewed pages keep working. Add `describeAction(action: string): string` to `api.ts` mapping known audit codes to Arabic sentences; unknown codes render the raw code muted and `dir=ltr`. Remove the three duplicate audit tables (Overview, Security, Recovery logs).

6.4 **Licenses.vue**: features become chips with suggestions (`pro, database, storage, ai`) instead of a comma string (keep submitting the same array); duration is "دائم" radio or a days field (do not use 0 in the UI; still send 0 for permanent); explain the three binding modes in one line each; presets "ترخيص جهاز واحد" and "ترخيص حساب". Show the one-time code with a "نسخ كرسالة" button producing: `رمز التفعيل: <code>\nصالح حتى <date>`.

6.5 **Formatting helpers** in `api.ts`: `formatBytes(n)` (KiB/MiB/GiB, `dir=ltr` wrapped), `formatState(s)` for raw state strings. Use them in Grid cells that show raw bytes or raw states (Resources storage/objects tables).

6.6 **Providers**: keep as is, add a copy button to the webhook URL `<pre>`. "Test connection" only if a safe server endpoint already exists; do not invent one.

6.7 **Server-side search**: Resources users/files search runs client-side over the newest 100 records. If the API already supports a `q` parameter use it; if not, leave the placeholder text honest ("آخر 100") and note it in `HANDOFF.md`. Do not change the API for this in this task.

6.8 **Usage page**: build `pages/Usage.vue` per `docs/DISK-USAGE.md`.

---

## Phase 7 (optional, last): formatting

The source is written as dense one-line statements, which makes review slow. As the **very last commit**, and only if everything else is committed, add Prettier as a dev dependency and format `src/` with print width 120. Make this a formatting-only commit so the earlier diffs stay readable. Re-run `npm run check && npm run build`.

---

## Out of scope

Backend rewrites, new providers, Crash Reporting, light/dark theme polish beyond variables, i18n, any deploy. Do not add features that are not listed here.
