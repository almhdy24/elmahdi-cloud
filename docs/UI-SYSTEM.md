# Console design system

**Visual refresh v2 (warm paper).** Tokens: bg `#F7F4EE`, surface `#FFFFFF`, surface-2 `#FBF9F5`, line `#E8E2D6`, border `#8A8374` (input edges, 3.5:1), text `#1D2A2A`, muted `#5E6B68` (5.1:1 on bg, 5.6:1 on white), brand `#0F5E4D`, action `#0F6B58` (hover `#0B5546`), navy `#14303F`, gold `#D9A441` (small highlights only), warn `#C77700` with ink `#7A4A00`, danger `#C0392B`, info `#2563A8`, success `#1F8A5B` (text uses `--ok-text #14633F`). Radii: cards 20, controls 14, chips full. Elevation `--elev` replaces borders on cards. Numbers use tabular figures. Press feedback, sheet slide-up, toast slide and skeleton shimmer all stop under `prefers-reduced-motion`. Weights: bold only for page titles and key numbers; no Medium font file was added (not installed, to keep the build safe), so weight 500 falls back to regular and hierarchy comes from size and colour. Measured contrast pairs are listed in `UI-HANDOFF.md`.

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

## Arabic glossary (owner-approved)

| English | Arabic |
|---|---|
| Authentication | المصادقة |
| Database | قاعدة البيانات |
| Storage | التخزين |
| Licenses | التراخيص |
| Notifications | الإشعارات |
| Email | البريد |
| Analytics | التحليلات |
| AI Gateway | بوابة الذكاء الاصطناعي |
| Apps / App | التطبيقات / التطبيق |
| Providers | المزوّدون |
| Config / Remote Config | الإعدادات عن بُعد |
| Keys | المفاتيح |
| Environment | البيئة (إنتاج، اختبار، تطوير) |
| Platform | المنصة (أندرويد، iOS، ويب) |
| Package name | اسم الحزمة |
| Backup / restore | نسخة احتياطية / استعادة |
| Crash report | تقرير عطل |
| Forced update / maintenance | تحديث إجباري / صيانة |
| Healthy / needs attention / critical | سليم / يحتاج انتباهك / حرج |

Technical identifiers (App ID, project id, keys, URLs, versions, sizes) stay left-to-right inside `<bdi dir="ltr">`. Quantities go through `formatQty(used, limit, unit)` ("used / limit") or `formatOf` ("X من Y") in `api.ts`, which isolate each number and unit so they never reorder. Dates and times use `date()` and `clock()` (Western digits, Africa/Khartoum); show `tzLabel` where a time is the main fact.

## Console additions (v3)

- `src/format.ts`: pure helpers, safe for the SSR test. `formatQty(used, limit, unit)` and `qtyBytes(used, limit)` return one LTR-isolated "used / limit" unit; no limit reads "· بدون حد" and `pctOf` returns null (no bar, no percent). `relTime(seconds)` gives "قبل 5 دقائق".
- `normalizeView()`, `parseList()`, `friendly()` in `api.ts`: never read a view field without them; never show a raw exception.
- `ui/CodeSnippet.vue` (language label, copy), `CommandPalette.vue`, `Grid.vue` (status dots, monospace ID columns with copy).
- Page anatomy lives in `Shell.vue`: `pageInfo[section]` gives the description and help, `sectionTabs[section]` gives tabs.
- Density: `density` / `setDensity` in `api.ts`, `html[data-density=compact]` in `ui.css`.
- Test: `npm run test:ui` renders every page against `test/ui/fixtures/*.json`. Add a fixture when a new optional field appears.
