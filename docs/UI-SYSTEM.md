# Console design system

Tokens live in `panel.almhdy24.com/src/style.css` (`:root`) and `src/ui.css` (spacing, radii, `--target: 44px`, extra ok colours). Primitives live in `src/components/ui/`. Everything is additive: `Dialog`, `Grid`, `Scopes` and the `api.ts` exports keep their contracts.

## Rules

- Logical CSS only (`inline-start`, `margin-inline-*`, `inline-size`). No physical left/right.
- Touch targets 44px (`--target`). Visible focus ring (`:focus-visible`, 3px `--focus`).
- Colour pairs (`*-soft` background with `*-ink` text) are at least 4.5:1. Status is never colour alone: `Badge` has a shape marker and text, `InlineBanner` has an icon, `Meter` prints a word.
- Motion only in spinner, skeleton and refresh bar; all stop under `prefers-reduced-motion`.
- No emoji. Icons come from `ui/Icon.vue` (inline SVG, `aria-hidden` unless `label` is set).
- Arabic UI text, English code and docs.

## Primitives

| Component | Use |
|---|---|
| `Button` | `variant` default / primary / danger / quiet; `loading` + `loadingLabel` disables and shows a spinner. |
| `Badge` | `tone` ok / warn / danger / info / neutral. For states ("نشط", "متوقف"). |
| `Card` | Surface with optional `title` and `tone`. |
| `Field` | Label, one control in the slot, `hint`, `error` (announced with `role=alert`). |
| `EmptyState` | `title`, `text`, slot for the next action. Every empty list must offer one. |
| `Skeleton` | Replaces the word "loading". Give `lines` or `height` close to the final content. |
| `InlineBanner` | `tone` info / warn / danger / ok; `action` slot for a button. |
| `Toast` | Mounted once in `Shell.vue`. Call `inform('ما تغيّر', 'ok' | 'danger')`; say what changed. |
| `SegmentedControl` | `v-model`, `options`, `label`. For 2 to 4 exclusive choices. |
| `Sheet` | Bottom sheet on phones, centred on desktop, for pickers and lists. Use `Dialog` for anything that submits. Returns focus to the opener. |
| `Icon` | `name` from the set in the file. |

## Arabic glossary

| English | Arabic used in the UI |
|---|---|
| Project / Environment / App | مشروع / بيئة / تطبيق (Project and Environment names stay Latin in menus) |
| Production / test | الإنتاج / الاختبار |
| Draft / published | مسودة / منشور |
| Publish / roll back | انشر / ارجع إلى إصدار |
| Backup / restore | نسخة احتياطية / استعادة |
| Revoke / rotate (key) | اسحب / بدّل |
| Disable / enable (account) | علّق / نشّط |
| End sessions | أنهِ الجلسات |
| Crash report | تقرير عطل |
| Forced update | تحديث إجباري |
| Maintenance mode | وضع الصيانة |
| Disk budget | ميزانية المساحة |
| Healthy / needs attention / critical | سليم / يحتاج انتباهك / حرج |
