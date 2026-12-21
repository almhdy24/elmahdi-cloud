# Panel mobile polish

## Rules before implementation

Reviewed root guidance and READMEs, service and licensing notes, docs/* (including UI system, redesign, audits, handoffs, reviews, feature contracts and Plesk), router, CSS cascade, Vite and static headers.

- AGENTS and UI-SYSTEM govern the current English LTR console. Preserve documented service boundaries, scopes, project/environment switching, routes, API shapes, permissions, wording, destructive steps and secret handling. Use logical CSS, existing tokens, inline SVG, isolated user text, visible focus and reduced motion. Aim for 48px controls and at least 44px bar targets. Keep shared interfaces additive. Use small area-prefixed commits on ux/panel-mobile-polish. No dependencies or credentials.
- README and package scripts use Node >=20.19 or >=22.12, npm ci on a clean install, then npm run build in panel.almhdy24.com (vue-tsc --noEmit then vite build). Reuse installed modules here. Run npm run test:ui separately. One final NODE_OPTIONS=--max-old-space-size=1024 npm run build per owner. Browser exception approved for one local fixture page with RAM monitoring only.
- Vite empties dist/ and copies static/ including .htaccess. Serve contents directly at / with /assets/ and hash URLs /#/p/{project}/{env}/{section}, no rewrites. Only 127.0.0.1 selects local API. Production uses https://api.almhdy24.com/api/v1/ with the environment from the selected project.
- DEPLOY-PLESK sections 4–7 specify HTTPS, backup, File Manager extraction at /home/almhdy24.com/panel.almhdy24.com/, remove archive, directories 755 and files 644. Route static requests through Apache or mirror headers in nginx. Revalidate HTML and text, cache hashed JS/CSS/fonts immutable one year. Preserve CSP and dotfile/map denial.
- Full release tooling regenerates credentials. This panel-only update uses dist-zip/panel-almhdy24-YYYYMMDD-HHMM.zip in local time, safe ASCII filename, dist contents only, no maps, source, secrets, private files, tests or dev output. Leave release/, API and live sites alone. No deploy or tags.

## Route audit and fix order

| Priority | Surface | Risk and planned treatment |
|---|---|---|
| 1 | Shell, More, welcome, login | Tight bar, clipped PROD warning and little end clearance. Reserve nav plus safe inset, stack switch labels, keep menu and focus accessible. Check entry forms. |
| 2 | Analytics | Narrow override forces wide metrics and event actions. Restore labeled cards and contain wider tables. |
| 2 | Notifications / Push, Apps | Installation and package IDs compete with Copy. Align facts and reserve a separate copy track. |
| 2 | Feedback | Wrapping chips, uneven filters, long mixed previews and overlapping reply actions. Scroll chips, align controls and separate actions. |
| 2 | Notifications / In-app messages | Publish fields and footer compete with keyboard. Fit sheets to visible viewport and distinguish disabled actions. |
| 3 | Overview, Usage | Dense tiles and long quantities. Check gaps, wrapping and last card. |
| 3 | Config, Database | Long keys and revisions. Keep full copy values and wrapping inside cards. |
| 3 | Keys, Licenses | Long IDs, issuance forms and secret steps. Preserve guards and check footer reach. |
| 3 | Activity, legacy security/recovery redirects, App backups | Crowded action groups and audit values. Wrap buttons and clear fixed navigation. |
| 3 | Authentication, Storage, Objects | Long names and detail facts. Bound label column and isolate values. |
| 3 | Email, Providers, AI Gateway | Long addresses and route labels. Check shared tables, copy targets and forms. |
| 3 | Project settings, Trash | Wrapped labels and danger confirmations. Retain all safeguards and check spacing. |

Check 360, 390, 412, 768 and 1280 widths, both densities, bidi content, keyboard limits and archive parity. Shortcuts reuse the destination pages.
