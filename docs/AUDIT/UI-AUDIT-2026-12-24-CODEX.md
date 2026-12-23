# Elmahdi Cloud — Owner console UI/UX and product design audit

**Scope:** Independent, read-only review of the Vue console, its PHP owner API, supporting documentation and existing UI test harness.

**Method:** Source inspection of all 19 page components, shared components, routing, state management, three stylesheets, responsive rules and relevant backend handlers. No files were changed, no dependencies were installed, no network services were contacted, and no browser was opened.

**Overall assessment:** Elmahdi Cloud already has considerable functional depth. Its largest remaining weakness is the organization and presentation of that functionality. The next phase should concentrate on operational clarity, trustworthy state, contextual navigation and consistency.

The recommended direction is an **environment-aware developer infrastructure console** with its own restrained visual identity.

Throughout this audit, frontend paths are relative to `panel.almhdy24.com/src/` and backend PHP paths are relative to `api.almhdy24.com/app/Cloud/`, unless otherwise specified.

---

# 1. Top 20 usability issues

Ordered by developer impact, including operational risk.

| # | Where | Problem and developer impact | Recommended fix |
|---|---|---|---|
| 1 | `pages/Keys.vue`, `api.ts`, `components/SecretDialog.vue`, `components/ConfigFiles.vue` | **Rotating a key can generate configuration for the wrong app.** The request carries the form's selected app, while PHP rotates the key belonging to the original app. `change()` prefers the submitted app when constructing secret metadata. | Resolve rotation metadata from the selected existing key. Display the actual app, project and environment before generating configuration. This prevents shipping incorrectly bound SDK configuration. |
| 2 | `sync.ts`, `appBackup.ts`, `feedback.ts`, `push.ts`, `pages/Sync.vue`, `pages/AppBackups.vue` | **Feature state can survive context changes.** These modules retain reactive data independently of `api.ts`. Some requests check only the app slug, and others lack equivalent response guards. Two environments can have identically named apps. | Associate results with project, environment, app and request generation. Clear incompatible state immediately and disable actions until the correct data arrives. |
| 3 | `components/AddAppWizard.vue`, `Projects.php::apply()` | **Successful server registration can appear unsuccessful.** The wizard returns early when the response contains no secret. PHP legitimately returns no public key when only server-only scopes are selected. | Treat successful registration and key issuance separately. Complete registration, refresh Apps and direct the owner to server-key creation when applicable. |
| 4 | `pages/Sync.vue`, `sync.ts`, `SyncAdmin.php::switches()` | The switch editor initializes from an app's effective values, but saving changes environment-wide defaults. Targeting rules remain in place. “Turn sync off now” may therefore overstate the result. | Edit published defaults explicitly, display the selected app's effective values separately, and explain existing targeting rules before publication. This prevents unintended changes to other apps. |
| 5 | `components/PushPanel.vue`, `push.ts` | A previous audience preview can remain valid during the debounce period after changing app or audience. `canSend` depends on that preview. | Invalidate the preview immediately on every relevant change. Require a matching completed dry run before review and submission. This protects against unintended recipients. |
| 6 | `pages/Settings.vue`, `Shell.vue`, `components/TrashPanel.vue`, `main.ts` | Moving the last environment to Trash sends the owner to Welcome, where the normal Settings → Trash entry is unavailable. The temporary Undo toast is insufficient for later recovery. | Expose the existing `trash-list` and `trash-restore` workflow from Welcome and the owner menu. Recovery must remain discoverable without a live project. |
| 7 | `Shell.vue`, `components/ScopePicker.vue`, `api.ts` | Project, environment and app data scope are mixed across the header, picker, page selector and URL. `link()` also carries the app query into unrelated sections. | Establish project/environment as global context and make app or data-store scope explicit only on applicable pages. This reduces accidental work in the wrong store. |
| 8 | `pages/Overview.vue`, `Projects.php::view()`, `Platform.php::view()` | Overview combines selected-store storage and collection statistics with environment-wide requests, providers, backups and app activity. The scope is difficult to interpret. | Make Overview environment-focused. Label any store-specific figures explicitly and move detailed app statistics into Apps. |
| 9 | `pages/Overview.vue`, `pages/Providers.vue` | “All systems operational” can appear before optional checks complete or when checks fail silently. Provider enablement is also presented alongside health results. | Distinguish loading, checked, unavailable, configured and operational states. Use “No known issues” only when the relevant checks have completed. |
| 10 | `components/CommandPalette.vue`, `Shell.vue`, `pages/Resources.vue` | Search promises apps, keys and users, but app and key results open generic pages, and “Find user” discards the search term. Key data is only available in certain views. | Navigate to a prefiltered or selected resource, pass the user search term to the existing authentication search, and advertise only available search capabilities. |
| 11 | `pages/Overview.vue`, `pages/Licenses.vue`, `Projects.php`, `Licensing.php` | Setup completion checks can be inaccurate. Overview counts any active key as a public key. The Licenses guide reads `data.keys`, although the normal licenses view does not supply keys. | Use the existing keys view when an accurate check is necessary. Otherwise show “Check API keys.” Match the required app, key kind and scope. |
| 12 | `pages/Analytics.vue`, `Analytics.php::report()`, `Crashes.php::list()` | Analytics pagination describes `report.rows`, although the backend paginates custom events. Crashes also appear under filters that do not govern their results. | Place pagination directly under Custom events and count `report.events`. Separate crashes into a clearly scoped tab identifying the latest 50 groups. |
| 13 | `pages/Settings.vue`, `pages/Sync.vue`, `pages/AppBackups.vue`, `main.ts` | Unsaved changes can disappear during navigation, app switching or environment switching. Several pages already calculate dirty state. | Reuse those dirty checks in navigation and scope-change guards. Offer Save, Discard or Stay where appropriate. |
| 14 | `api.ts::change()`, `api.ts::refresh()`, `Shell.vue` | A successful mutation followed by a failed refresh can still produce a success toast alongside a general error. The owner cannot confidently identify the resulting state. | Distinguish “Saved,” “Saved, but refresh failed” and “Save failed.” Keep stale data visibly marked and make Retry repeat the read only. |
| 15 | `pages/Config.vue`, `pages/Database.vue`, `components/Dialog.vue` | JSON parsing can fail before entering `run()`. `Dialog.send()` catches the exception without necessarily setting a visible error. | Validate JSON before submission, identify the affected field and retain the entered content. Route local exceptions through the existing `friendly()` handling. |
| 16 | `pages/Database.vue`, `SqliteDatabase.php::define()` | “Schema and indexes” initializes and submits index information, but the template has no fields for editing indexes or unique constraints. | Expose the supported index and unique-field controls, with the backend's combined four-field limit and JSON-field restriction. |
| 17 | `pages/Keys.vue`, `pages/Apps.vue`, `components/SdkSnippets.vue` | SDK setup is divided between Apps, Keys and the one-time secret dialog. Apps recommends rotation to recover a configuration file, even though rotation immediately invalidates the old key. | Create one app-specific integration path. Recommend issuing an additional public key, shipping it, then retiring the old key when appropriate. Keep rotation explicit. |
| 18 | `components/Grid.vue`, `pages/Resources.vue`, `pages/Keys.vue`, `pages/Database.vue`, `pages/Feedback.vue` | Filtered-empty results frequently look like an empty installation. Several searches operate only on loaded rows. Feedback's clear-filter logic omits the app filter. | Distinguish empty resource, no matching results, unavailable data and disabled service. Show search coverage and provide a complete Clear filters action. |
| 19 | `pages/Activity.vue`, `components/OwnerSessions.vue`, `pages/Usage.vue`, `pages/Settings.vue` | Environment audit history, owner sessions, recovery, account alerts and host-wide storage are distributed across project-oriented pages. | Separate environment operations from owner-wide administration in navigation and page headings. This makes the effect of each action predictable. |
| 20 | `pages/Overview.vue`, `pages/Apps.vue`, `pages/Analytics.vue`, `pages/Usage.vue`, `Platform.php` | Consumption is fragmented. “Usage and disk” primarily covers disk usage, while request limits and refusals appear elsewhere. Overview directs refusals to Analytics, whose report does not include refusal breakdowns. | Add a per-app usage view using the existing Apps usage payload. Show requests, daily limits, refusals and applicable AI/mail metrics together. Keep hosting storage separate. |

The first six issues should be addressed before visual redesign work begins.

---

# 2. Top 15 visual design problems

These are findings from template structure and CSS cascade analysis. Actual rendered appearance remains subject to visual verification.

| # | Where | Problem and impact | Recommended fix |
|---|---|---|---|
| 1 | `style.css`, `ui.css`, `firebase.css` | Multiple generations of styling redefine the same components. Final appearance depends heavily on selector specificity and import order. | Establish one authoritative definition per component and consolidate overrides incrementally. This makes future design changes predictable. |
| 2 | `pages/Overview.vue`, `ui.css` | The status strip, onboarding guide, attention cards, metric tiles, health panel, activity and service list compete for attention. | Reduce Overview to operational status, actionable issues and a compact service summary. Developers can locate problems faster. |
| 3 | `firebase.css:19–47`, `components/ui/Button.vue` | Nearly every button uses a rounded pill with generous inline padding. Secondary operations become visually prominent and consume table space. | Reserve filled treatment for the main action. Use restrained rectangular buttons and quiet text actions for secondary operations. |
| 4 | `firebase.css:49–55`, `pages/Apps.vue`, `pages/Licenses.vue` | Labelled controls reach 56px high while other controls use roughly 40px. Dense technical forms become unnecessarily long. | Standardize desktop field heights and use larger touch targets on mobile. This improves scanning and reduces scrolling. |
| 5 | `firebase.css:118–130`, `ui.css`, `style.css` | Tables, panels, settings forms, empty states and status strips receive similar bordered containers. | Use boundaries according to content hierarchy. Prefer one table surface and simple section dividers for related content. |
| 6 | `Shell.vue`, `labels.ts`, `firebase.css:107–115` | Breadcrumb, heading, explanatory text and “Learn how it works” repeat on most pages before the main task. | Reduce the standard heading to title, relevant scope and primary action. Make guidance contextual and collapsible. |
| 7 | `pages/Settings.vue`, `pages/Activity.vue`, `pages/Notifications.vue`, `ui.css`, `firebase.css` | Navigation uses both pill-shaped `.linkbar` and underlined `.tabs`. Similar interactions look unrelated. | Use one underlined local-navigation style so developers recognize sibling views immediately. |
| 8 | `components/Grid.vue`, `ui.css:269–290`, `firebase.css:124–130` | Desktop tables mix 13px data, fixed row heights, automatic copy buttons and variable wrapping. Technical values can dominate the row. | Define explicit column types and density rules. Align numbers, isolate identifiers and provide deliberate overflow handling. |
| 9 | `components/Grid.vue`, `components/ui/Badge.vue`, `pages/Overview.vue` | Status presentation varies between plain text, dots, badges and colored shapes. Grid derives styling from English header text. | Standardize textual status indicators with explicit semantic tones. This improves recognition across services. |
| 10 | `components/ui/Illustration.vue`, `components/ui/EmptyState.vue`, `components/Grid.vue` | The same generic illustration is reused for unrelated empty states, including compact tables. | Use concise text for routine empty tables. Reserve a small relevant illustration for first-use onboarding where it contributes meaning. |
| 11 | `style.css`, `ui.css`, `firebase.css`, `main.ts` | Typography includes competing font stacks and repeated heading overrides. | Use the bundled Roboto consistently, with Tajawal for Arabic glyphs and the existing monospace stack for technical data. |
| 12 | `firebase.css:92–102`, `Shell.vue` | Amber is shared by the brand mark and production warning. This weakens the distinction between identity and risk. | Give EC a restrained blue identity and reserve amber for production and warnings. |
| 13 | `pages/Usage.vue`, `components/Meter.vue` | The history line spaces measurements equally even when dates are missing. The visualization can suggest a different rate of change. | Position points by actual date or show a measured-history table with clear dates and values. |
| 14 | `pages/Config.vue`, `pages/Database.vue`, `components/ConfigFiles.vue` | Large JSON and code blocks appear directly alongside settings, editable values and confirmation controls. | Use compact previews, expandable formatted code and consistent copy controls. This keeps routine tasks visually dominant. |
| 15 | `ui.css:277`, `firebase.css:260–266`, `components/Grid.vue` | Copy affordances depend on hover, device capabilities and several overriding rules. | Provide a consistent discoverable copy affordance, keyboard focus visibility and reliable failure feedback. This makes identifiers easier to work with. |

The existing theme already avoids most decorative dashboard conventions. Preserve its flat surfaces and restrained palette while simplifying the component treatments.

---

# 3. Navigation and information architecture assessment

## 3.1 Current structure

The sidebar in `Shell.vue` contains 19 destinations.

```text
Overview

Build
  Remote Config
  Authentication
  Database
  Storage
  App data backups
  Sync
  Licenses

Engage
  Notifications
  Feedback
  Email
  Analytics
  AI Gateway

Manage
  Apps
  API keys
  Providers
  Activity and backups
  Usage and disk
  Project settings
```

### What works

- `main.ts` gives each environment a stable hash route.
- The project and environment remain visible in `Shell.vue`.
- Production receives a persistent warning.
- Storage's Local and R2 views share a logical parent.
- The router preserves older Security and Recovery destinations through redirects.
- Individual pages load lazily.
- Theme, density, sign-out and keyboard search already have appropriate global placement.

These are useful foundations and should remain.

### What needs improvement

**Apps and API keys are too far down.**  
`Shell.vue` places the resources needed for initial integration under Manage. Registering an app and understanding its credentials are foundational developer tasks. They should appear immediately after Overview.

**Engage is an unsuitable category for AI Gateway and Analytics.**  
`pages/Ai.vue` configures technical routing, providers, pricing and token limits. `pages/Analytics.vue` provides monitoring and product insights. Grouping them with notifications makes both harder to locate.

**Activity and backups combines several operational domains.**  
`pages/Activity.vue` switches between audit history, owner sessions and environment backups. These tasks have different scopes and different levels of operational risk.

**Project settings contains environment-specific controls.**  
`pages/Settings.vue` changes the selected environment's services, registration, quota and enabled state. Its heading should communicate that scope.

**No independent feature-flags destination is necessary.**  
`pages/Config.vue` already handles typed values and targeting rules. A distinct local subsection within Remote Config would make flags discoverable without duplicating configuration state.

## 3.2 Project and environment selection

Current implementation:

- Header selection in `Shell.vue`.
- Project and environment controls in `components/ScopePicker.vue`.
- Persistent IDs through `api.ts::lastContext()`.
- Additional data selectors for relevant pages.
- Automatic single-private-app selection in `Shell.vue`.

The overall model is appropriate, but the relationship between these controls needs clarification.

| Context | Recommended presentation | Reason |
|---|---|---|
| Project | Persistent name with accessible project ID | Identifies the administrative boundary. |
| Environment | Persistent environment label, with special production treatment | Prevents accidental production changes. |
| App | Local selector on app-specific services | Identifies which app is being configured. |
| Data store | Explicit Shared or Private app store selector | Explains why records differ between apps. |
| Owner/platform | Visible “All projects” or “Owner account” label | Prevents assumptions that global actions affect one environment. |

`ScopePicker.vue::selectProject()` currently prefers the matching environment name, then `test`, then the first available environment. Retain this convenience, but show the destination environment before the user commits a switch. The fallback may otherwise unexpectedly land in Production.

## 3.3 Service enablement

The console needs a clearer distinction between service enablement, credentials and individual app permissions.

The backend supports several different configuration layers.

| Configuration layer | Existing backend support | Appropriate UI location |
|---|---|---|
| Environment services | `Projects.php::apply('settings')` | Environment settings |
| App permissions and limits | `Platform.php::saveApp()` | Apps |
| API key scopes | `Projects.php::apply('issue')` | API keys |
| External credentials | `Platform.php::change('connector')` | Providers |
| AI routes | `Platform.php::change('ai-route')` | AI Gateway |
| License requirements | `Projects.php::apply('license-policy')` | Licenses |
| Sync defaults and quotas | `SyncAdmin.php` | Sync |
| App backup settings | `AppBackup.php` | App data backups |

Only five services are directly controlled through the environment's services array.

- Remote Config
- Authentication
- Database
- Storage
- Licenses

Avoid presenting every sidebar destination as an equivalent enable/disable switch.

For example, a functional push configuration depends on an appropriate app scope, key, registered device and provider. A single green “Enabled” label would conceal useful diagnostic information.

---

# 4. Comparison with Firebase and Google Cloud Console patterns

This is a conceptual design comparison using established console patterns. Current external interfaces were not accessed.

## Patterns worth adopting

| Pattern | Application to Elmahdi Cloud | Developer benefit |
|---|---|---|
| Persistent resource context | Improve `Shell.vue` and `ScopePicker.vue` | Developers always know where a change will apply. |
| Resource-first navigation | Move Apps and API keys near Overview | Integration becomes easier to discover. |
| Consistent service-page layouts | Standardize headings, tabs, toolbars and tables | Developers learn one interaction model. |
| Contextual setup guidance | Improve `Overview.vue`, `Licenses.vue`, `Apps.vue` | Blockers lead directly to the necessary configuration. |
| Compact operational tables | Extend `Grid.vue` | More resources can be compared without scrolling through cards. |
| Explicit published and draft states | Improve `Config.vue` | Developers understand what installed apps actually receive. |
| Separate monitoring and configuration | Reorganize `Analytics.vue`, `Activity.vue`, `Usage.vue` | Investigation and configuration are easier to distinguish. |
| Resource-specific settings | Retain local service settings | Avoids a single oversized settings page. |
| Consistent operational terminology | Consolidate `labels.ts` and page text | Reduces uncertainty about similarly named actions. |
| Progressive disclosure | Collapse tutorials, SDK samples and advanced options | Experienced users reach recurring tasks faster. |

## Patterns to avoid

- Organization hierarchies and multi-tenant resource structures.
- IAM roles, project membership and enterprise permission screens.
- Large service marketplaces.
- Customizable dashboard widgets.
- Decorative charts and oversized KPI cards.
- Multiple global navigation levels.
- A separate dashboard for every service.
- AI assistants or generated recommendations occupying primary workspace space.
- Google branding, proprietary visual assets or an exact copy of Google's interface.
- Prominent billing terminology when the available data represents technical usage and owner-entered hosting budgets.

Elmahdi Cloud should borrow the predictability and operational clarity of mature developer consoles while retaining the simplicity appropriate to a single owner.

---

# 5. Maintainability assessment of the UI code

## 5.1 Architecture assessment

| Area | Assessment | Evidence |
|---|---|---|
| Framework | Strong foundation | Vue 3, TypeScript and Vue Router in `main.ts` and `package.json`. |
| Route structure | Good foundation | Explicit project/environment routes and lazy-loaded pages. |
| API integration | Generally strong, increasingly overloaded | `api.ts` combines requests, formatting, routing, session state, notifications and data context. |
| Shared components | Useful but inconsistently adopted | `components/` and `components/ui/` coexist with extensive native markup. |
| CSS architecture | Highest visual maintenance risk | Approximately 1,007 lines across three overlapping global stylesheets. |
| State isolation | Needs correction | `feedback.ts`, `push.ts`, `sync.ts`, `appBackup.ts` independently retain reactive state. |
| Error handling | Good infrastructure with gaps | `messages.ts`, `Dialog.vue`, `ErrorChip.vue`, `api.ts`. |
| Automated testing | Substantial SSR coverage | `panel.almhdy24.com/test/ui/run.mjs` contains 761 lines of fixture, helper and source checks. |

## 5.2 Duplicate or overlapping components

| Existing implementation | Overlap | Recommendation |
|---|---|---|
| `components/CodeBlock.vue` and `components/ui/CodeSnippet.vue` | Code display and clipboard handling | Adopt `CodeSnippet` as the standard implementation and retain compatibility where needed. |
| `components/NavIcon.vue` and `components/ui/Icon.vue` | SVG lookup and rendering | Retain their icon sets, standardize rendering conventions and consolidate duplicate geometry where practical. |
| `components/Dialog.vue`, `components/ui/Sheet.vue`, `components/AddAppWizard.vue`, `components/SecretDialog.vue`, `components/Relogin.vue` | Native dialog lifecycle, cancellation and focus handling | Reuse small focus and lifecycle helpers. Preserve specialized secret and session behavior. |
| `components/ui/Card.vue` and native `.ui-card` sections | Surface structure | Prefer semantic sections with one shared surface style. Avoid wrapping everything in another component. |
| `components/Grid.vue` and `components/ui/EmptyState.vue` | Empty-result presentation | Allow Grid to reuse the standard empty-state treatment. |
| `components/Grid.vue`, `components/CopyValue.vue`, `components/ErrorChip.vue`, `components/ConfigFiles.vue` | Clipboard operations | Share a small clipboard helper with explicit success and failure behavior. |
| `pages/Apps.vue` and `components/AddAppWizard.vue` | App registration defaults and payload construction | Share default values and validation while preserving both quick and advanced registration. |

## 5.3 Routing and navigation debt

`main.ts`, `Shell.vue`, `labels.ts` and `components/CommandPalette.vue` maintain overlapping lists of routes, names and navigation relationships.

This already produces a concrete inconsistency. `labels.ts` assigns both `storage` and `objects` the title Storage. The palette builds its page list from those titles, which can produce indistinguishable search results.

Introduce a small typed navigation definition containing:

- Route name.
- Display title.
- Sidebar group.
- Parent service, where applicable.
- Search aliases.
- Applicable scope.
- Optional mobile shortcut.

Continue using Vue Router and the existing page files. A generalized navigation framework would add unnecessary complexity.

## 5.4 CSS architecture

Current load order in `main.ts`:

```text
style.css
ui.css
firebase.css
```

Each file contains meaningful styling, but all three also redefine previously established layouts and components.

Examples include:

- Sidebar widths progressing through several values before the current 256px token.
- Page headings defined at 25px, 22px, 20px and finally 24px on desktop.
- Table rows repeatedly redefined before the final 52px or compact 36px values.
- Multiple button, dialog, card and form-control treatments.
- Legacy `.hero` and other dashboard-oriented styling in `ui.css`.

**Recommended cleanup approach:** migrate one component family at a time, retaining the current import order until each migrated family has been verified.

Avoid a fourth stylesheet containing another redesign override layer.

---

# 6. Mobile UX assessment

The console has clearly received substantial mobile-specific attention. Its existing foundations are stronger than a typical desktop dashboard adapted at the last moment.

## Existing strengths

- `Shell.vue` provides mobile quick navigation.
- `style.css` converts tables into stacked rows.
- `firebase.css` accounts for bottom navigation and safe-area insets.
- `components/useSheetFocus.ts` handles visual viewport changes caused by the keyboard.
- `components/Dialog.vue` and `components/ui/Sheet.vue` use native modal behavior.
- `firebase.css` includes short-viewport adjustments.
- `ui.css` supports reduced motion.
- Important controls receive larger touch targets at mobile breakpoints.

## Main mobile problems

| Where | Finding | Improvement |
|---|---|---|
| `Shell.vue`, `firebase.css` | The bottom navigation is 80px high, with additional safe-area clearance. Production adds a persistent warning above the header. | Reduce unnecessary vertical spacing and test a more compact navigation height while retaining accessible touch targets. |
| `Shell.vue` | Both the hamburger and More button open the same general menu. | Use a single predictable navigation entry or give the header control a distinct purpose. |
| `Shell.vue`, `ui.css:262–266` | Help is hidden on smaller screens, although the desktop account menu does not provide an equivalent Help entry. | Add Help to the account menu or More sheet so phone users retain access. |
| `firebase.css:260–266`, `pages/Keys.vue`, `pages/Apps.vue`, `pages/Licenses.vue` | Secondary columns disappear below 631px. These include key scopes, data sharing, license features and devices. | Provide a compact details expansion or sheet for hidden fields. Important information must remain reachable. |
| `components/Grid.vue` | A full desktop table can become a very long collection of repeated labels and values. | Use a compact summary row with selected details expanded on demand for wide datasets. |
| `components/PushPanel.vue`, `style.css:74`, `ui.css:256` | The push preview uses `<aside>`, while global sidebar CSS hides and positions all `aside` elements. This can suppress the preview on mobile and impose sidebar rules on desktop. | Scope sidebar styles to the shell's direct navigation element. Keep the preview in the normal responsive page layout. |
| `components/Grid.vue::place()` | Fixed-position row menus calculate physical right and top coordinates, with limited horizontal viewport handling. | Clamp menus to the available viewport and use a simple action sheet on narrow devices where needed. |
| `pages/Apps.vue`, `pages/Licenses.vue`, `pages/Email.vue` | Long forms require extensive vertical navigation, especially with the keyboard open. | Group related fields, collapse optional settings and keep the primary action accessible. |
| `pages/Usage.vue`, `pages/Analytics.vue` | Large comparison tables become extremely verbose when every metric stacks vertically. | Prioritize the resource name and essential quantities, then expose the full breakdown in details. |

The existing breakpoint strategy is workable. Improve it incrementally and verify it on real devices.

---

# A. Current UI/UX audit — Summary

## Product maturity

| Dimension | Assessment |
|---|---|
| Functional coverage | Strong |
| Developer integration workflow | Needs improvement |
| Project and environment awareness | Good foundation |
| App and data-store scope clarity | Needs improvement |
| Operational monitoring | Fragmented |
| Visual consistency | Moderate |
| Information hierarchy | Needs improvement |
| Error recovery | Moderate |
| Mobile foundations | Good |
| Accessibility foundations | Good, with interaction gaps |
| UI maintainability | Moderate |
| Backend compatibility | Strong foundation |

These are qualitative source-based assessments.

## The central product problem

The console exposes most of the information an owner needs, but answering a simple operational question can require visiting several unrelated pages.

For example, diagnosing why an application cannot access a service may require checking:

1. Whether the environment is paused.
2. Whether the service is enabled.
3. Whether the app is enabled.
4. Whether the app permits the required scope.
5. Whether the issued key includes that scope.
6. Whether the necessary provider is configured.
7. Whether a quota or license policy blocks the request.

The console should present these relationships contextually using the data already available.

## What to preserve

- Vue 3 and TypeScript.
- Vue Router and existing hash URLs.
- Lazy-loaded pages.
- Environment and production indicators.
- One-time secret handling.
- Password re-entry and destructive confirmations.
- Existing typed error messages.
- Dark mode and density preferences.
- Arabic user-content support.
- Existing SDK configuration generation.
- SSR fixture coverage.
- The single-owner product model.

---

# B. Proposed information architecture and sidebar structure

The following structure uses existing pages, supported owner actions and lightweight frontend subdivisions.

```text
ELMAHDI CLOUD

[ Project / Environment selector ]

Overview

DEVELOP
  Apps
    SDK setup
    Permissions and limits
    Usage today

  API keys

  Remote Config
    Values and flags
    Maintenance and updates
    Publish history

  Authentication

  Licenses
    Licenses
    Free trials
    Admin API

DATA
  Database

  Storage
    Local
    Cloudflare R2

  Sync
    Status and switches
    Groups
    Retention and quotas

  App data backups

MESSAGING
  Notifications
    In-app messages
    Push notifications

  Email

  Feedback

INTEGRATIONS
  Providers

  AI Gateway

MONITOR
  Analytics
    Usage
    Events and retention
    Crashes

  Activity
    Audit log
    Environment backups

ADMINISTRATION
  Environment settings
    General
    Services
    Registration
    Danger zone

  Hosting and disk
    Disk usage
    Storage budget
    Measurement history

OWNER MENU
  Sessions
  Owner alerts
  Trash
  Appearance
    Theme
    Density
  Help
  Sign out
```

### Implementation boundaries

Most second-level entries should be local tabs or section links. Permanently expanding every subsection in the sidebar would recreate the current density problem.

Retain existing route names where possible.

| Proposed destination | Existing implementation |
|---|---|
| Apps and SDK setup | `pages/Apps.vue`, `components/SdkSnippets.vue` |
| Usage today | Existing `apps` view from `Platform.php` |
| Values and flags | `pages/Config.vue` |
| Maintenance and updates | Existing gate editor in `pages/Config.vue` |
| Crashes | `pages/Analytics.vue`, `Crashes.php` |
| Environment backups | `pages/Activity.vue?tab=backups` |
| Sessions | `pages/Activity.vue?tab=sessions` |
| Hosting and disk | `pages/Usage.vue` |
| Owner alerts | Existing `alert-settings` action in `pages/Settings.vue` |
| Trash | `components/TrashPanel.vue` |
| Environment settings | Existing `settings` route |

The primary change is discoverability. Existing URLs and backend requests can remain compatible.

## Recommended Overview structure

```text
Overview                                 [Refresh]

Project name / Production
Environment enabled  ·  Last refreshed 14:32

Needs attention                                      2
--------------------------------------------------------
API requests     mobile       92% used       View limits
Backups          desktop      9 days old     View backups

Environment services
--------------------------------------------------------
Service              Status       Detail          Action
Remote Config        Enabled      Revision 12     Open
Authentication       Enabled      Registration    Open
Database             Enabled                      Open
Storage              Enabled                      Open
Licenses             Disabled                     Configure

Usage today · UTC
--------------------------------------------------------
Requests             Refused       AI/email failures
84,210               12            3

View app usage                         View activity
```

The numbers above are illustrative layout content, not measured repository data.

For a fresh environment, replace the operational summary with a compact setup checklist.

For an established environment:

- Show urgent issues first.
- Keep service state visible.
- Limit consumption summaries to useful quantities.
- Link to the detailed resource.
- Move server diagnostics and operational job details into a dedicated expandable diagnostics section or Activity view.
- Keep the full audit trail in Activity.

This gives Overview a clear responsibility.

---

# C. Recommended design system

## C.1 Visual principles

1. One primary action per task area.
2. Content-led hierarchy.
3. Compact, readable tables.
4. Neutral surfaces with subtle separators.
5. Restrained semantic color.
6. Persistent resource context.
7. Technical identifiers displayed consistently.
8. Charts only where trends or proportions answer a real question.
9. English LTR interface with direction-aware user content.
10. Inline SVG icons with accessible labels where necessary.

## C.2 Color tokens

Retain the majority of the existing palette in `style.css`.

| Existing token | Recommended light | Recommended dark | Purpose |
|---|---|---|---|
| `--bg` | `#FFFFFF` | `#131314` | Main workspace |
| `--surface` | `#FFFFFF` | `#1E1F20` | Dialogs and resource surfaces |
| `--surface-2` | `#F8F9FA` | `#282A2C` | Table headings and subtle grouping |
| `--surface-3` | `#F1F3F4` | `#333537` | Disabled and secondary surfaces |
| `--text` | `#1F1F1F` | `#E3E3E3` | Primary text |
| `--muted` | `#444746` | `#C4C7C5` | Secondary explanations |
| `--line` | `#DADCE0` | `#444746` | Dividers and table rows |
| `--border` | `#747775` | `#8E918F` | Interactive control boundaries |
| `--accent` | `#0B57D0` | `#A8C7FA` | Primary actions, links and selection |
| `--accent-soft` | `#D3E3FD` | `#0842A0` | Selection background |
| `--ok` | `#146C2E` | `#6DD58C` | Successful operation |
| `--warn` | `#8D5A00` | `#FFB74D` | Warning |
| `--danger` | `#B3261E` | `#F2B8B5` | Destructive actions and critical failures |
| `--focus` | `#0B57D0` | `#A8C7FA` | Keyboard focus |

Keep `--amber`, `--amber-soft` and `--amber-ink` for production and warning treatments.

Use `--accent` for the Elmahdi Cloud identity. The EC monogram can remain.

Introduce no additional accent families unless a chart genuinely requires them.

## C.3 Typography

Use the existing font resources loaded through `main.ts` and `style.css`.

| Role | Size / line height | Weight | Purpose |
|---|---|---|---|
| Page title | 24 / 32px | 400 | Clear page identity |
| Mobile page title | 22 / 28px | 400 | Preserve workspace |
| Section heading | 16 / 24px | 500 | Functional hierarchy |
| Subsection heading | 14 / 20px | 500 | Group settings |
| Body | 14 / 20px | 400 | Standard application text |
| Table body | 13–14 / 20px | 400 | Dense technical information |
| Table heading | 13 / 20px | 500 | Column scanning |
| Field label | 13 / 18px | 500 | Readable form structure |
| Supporting text | 12–13 / 18px | 400 | Secondary guidance |
| Code and IDs | 13 / 20px | 400 | Technical identifiers |

Recommended font stack:

```css
--font-sans: Roboto, "Segoe UI", system-ui, Tajawal, sans-serif;
--font-mono: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
```

Keep tabular numbers for metrics. Preserve `dir="auto"` and `<bdi>` for user-generated names, Arabic content and mixed-direction text.

Technical identifiers, API paths and code examples remain LTR.

## C.4 Spacing

Reuse the existing `ui.css` spacing scale.

| Token | Value | Use |
|---|---:|---|
| `--space-1` | 4px | Icon and label relationships |
| `--space-2` | 8px | Related actions |
| `--space-3` | 12px | Compact groups |
| `--space-4` | 16px | Standard sections and mobile gutters |
| `--space-5` | 24px | Desktop gutters and major groups |
| `--space-6` | 32px | Major page divisions |

Compact mode should principally adjust table rows, toolbars and list spacing. Avoid shrinking all spacing globally, which can reduce the readability of forms and warnings.

## C.5 Borders and elevation

| Element | Recommendation |
|---|---|
| Main content | Flat background |
| Resource table | 1px `--line`, 8px radius |
| Input | 1px `--border`, 4px radius |
| Standard button | 4–8px radius |
| Status badge | Small rounded shape |
| Desktop dialog | 12–16px radius |
| Mobile sheet | 12–16px upper corners |
| Dropdown | Existing `--shadow-menu` |
| Modal | Existing `--shadow-dialog` |
| Ordinary section | No elevation |

Reduce the existing `--radius-dialog:28px` for technical forms. More restrained dialog geometry makes long configuration workflows feel consistent with the rest of the application.

## C.6 Components

### Buttons

| Variant | Use |
|---|---|
| Primary | Create, Save, Publish |
| Secondary | Edit, Configure, Review |
| Quiet | Cancel, Copy, Learn more |
| Destructive | Revoke, Delete, Restore over existing data |
| Icon | Refresh, search, contextual menus |

Separate ordinary destructive entry actions from final destructive confirmation. A row-level Delete action can use restrained danger text. Its confirmation may use a filled danger button.

### Tables

Extend `components/Grid.vue` rather than introducing a table dependency.

Recommended behavior:

- Semantic column definitions.
- Stable row identifiers.
- Numeric alignment.
- Explicit copyable values.
- Consistent status cells.
- Resource-specific action labels.
- Optional secondary details on phones.
- Clearly placed filters and pagination.
- Empty and filtered-empty states.
- Local sorting explicitly limited to loaded data.

Suggested density:

| Element | Comfortable | Compact |
|---|---:|---:|
| Header row | 44px | 36px |
| Data row | 44–48px | 36px |
| Toolbar controls | 40px | 36px |
| Touch controls | 44–48px | 44–48px |

### Forms

- Labels above fields.
- Desktop input height around 40–44px.
- Mobile input height around 48px.
- Related numeric fields grouped horizontally when space permits.
- Units placed beside the relevant value.
- Visible save and discard behavior.
- Explicit immutable fields with explanations.
- Inline validation linked programmatically to the field.
- Optional advanced sections collapsed by default.
- Destructive settings separated from routine configuration.

### Navigation

- Preserve the existing approximately 256px desktop sidebar.
- Keep a single selected navigation treatment.
- Use consistent underlined local tabs.
- Use breadcrumbs for meaningful hierarchy.
- Keep the selected environment visible during dialog operations.

---

# D. Page-by-page improvements

## D.1 Overview — `pages/Overview.vue`

**Priority: High**

- Replace broad operational claims with evidence-based status.
- Sort attention items by severity.
- Separate general information from actual incidents.
- Show current service state near the top.
- Remove duplicated request, storage and error statistics.
- Collapse onboarding once core setup is complete.
- Use completed checks and accurate key information.
- Move detailed provider, server and activity listings into their relevant destinations.

**Why:** The owner should identify problems and navigate to their resolution within seconds.

## D.2 Apps — `pages/Apps.vue`, `components/AddAppWizard.vue`

**Priority: Critical**

- Fix successful registration without an issued public key.
- Make app identity, platform and lifecycle state immediately visible.
- Explain immutable sharing decisions before completing registration.
- Reuse defaults between the wizard and advanced form.
- Provide direct SDK setup and API key links for each selected app.
- Display today's usage alongside daily request limits using the existing Apps view.
- Format AI budgets in a readable USD representation while retaining the exact micro-USD backend value.
- Use the standard Khartoum date formatter for lifecycle dates instead of `toLocaleString()`.

**Why:** Apps is the central resource connecting identity, credentials, quotas, storage and SDK configuration.

## D.3 API keys — `pages/Keys.vue`

**Priority: Critical**

- Correct the key-rotation app association.
- Default the issuance form to the explicitly selected app.
- Exclude archived or pending-deletion apps from eligible issuance choices.
- Explain public versus server keys before scope selection.
- Disable issuance when no valid scope is selected.
- Add local filters for key type and status.
- Show exact last-use times on demand, explaining the hourly recording resolution.
- Make scopes accessible on mobile.
- Indicate that the view returns at most 100 keys, with active keys prioritized.

Keep the existing label, rename, rotate and revoke capabilities.

**Why:** Credential operations can immediately affect installed applications.

## D.4 Authentication — `pages/Resources.vue`

**Priority: High**

- Make Shared users and Private app users explicit.
- Label search coverage as latest users or server search.
- State the 100-result maximum.
- Distinguish an empty store from no search matches.
- Place registration state near the page title with a direct configuration link.
- Keep suspension and session termination as separate operations.
- Preserve the current explanation that account deletion belongs to the app user.

**Why:** Authentication administration must identify the exact account store and explain the effects of each action.

## D.5 Licenses — `pages/Licenses.vue`

**Priority: High**

- Correct the missing-key setup check.
- Keep License, Free trials and Admin API as local navigation.
- Collapse the setup guide after successful configuration.
- Show binding type, expiry, devices and features through a concise row and details view.
- Identify which user store supplies account bindings.
- Handle an Authentication-to-Licenses deep link when the account is outside the latest 100 active users returned by `Licensing.php`.
- Show the consequences of policy changes before submission.

**Why:** License administration combines customer access, device limits and credential requirements. Misleading setup or account selection has direct operational consequences.

## D.6 Remote Config and feature flags — `pages/Config.vue`

**Priority: High**

Recommended local navigation:

```text
Values and flags | Maintenance and updates | Publish history
```

- Keep draft and published revision clearly differentiated.
- Compute a local summary of added, removed and changed keys before publishing.
- Show targeting-rule counts and affected types.
- Add inline JSON validation.
- Correct the Publish button's unconditional “No changes in the draft” title.
- Explain that rollback publishes a new revision and replaces the current draft.
- Show the existing 40-revision history limit.

The API returns revision metadata for history. Avoid offering historical content comparison unless that content is already available.

**Why:** Developers need confidence about what will change in running applications.

## D.7 Database — `pages/Database.vue`

**Priority: High**

- Replace a long series of collection buttons with a compact collection list or selector.
- Surface the supported index and unique-field settings.
- Show document ID, owner and revision explicitly.
- Present a short document preview with formatted JSON in details.
- Validate JSON locally.
- Preserve existing revision and schema-version protections.
- Identify page-only search and provide previous-page navigation through locally retained cursors.

**Why:** Technical inspection should make document identity, structure and concurrency protections visible.

## D.8 Storage — `pages/Resources.vue`

**Priority: High**

Retain Local and Cloudflare R2 tabs.

### Local

- Label the selected store accurately.
- Distinguish app quota from the selected store's file usage.
- Keep file search visibly limited to loaded results.
- Include file name and applicable scope in deletion confirmation.

### Cloudflare R2

- Show provider configuration state.
- Keep app usage, quota and object state visible.
- Label the latest-100-files limit.
- Correct empty-state text that currently infers a missing scope from backend availability.

**Why:** Local files, R2 objects and hosting disk are separate accounting and access domains.

## D.9 Sync — `pages/Sync.vue`, `sync.ts`

**Priority: Critical**

- Separate app effective state from published environment defaults.
- Display whether targeting rules override defaults.
- Clearly identify environment-wide publication in both normal and emergency switch actions.
- Refresh effective state after writing.
- Prevent old groups and settings from appearing under a newly selected app.
- Preserve encrypted-data boundaries and truncated group identifiers.
- Keep retention, quotas and group management distinct from switch configuration.

**Why:** A single configuration change can affect several installed applications and their ability to exchange data.

## D.10 App data backups — `pages/AppBackups.vue`

**Priority: High**

- Keep the distinction from environment snapshots prominent.
- Bind loaded statistics to the complete selected context.
- Group retention, per-user and per-app limits.
- Display backup counts, storage consumption and newest backup together.
- Make the selected app and user explicit when purging data.
- Collapse SDK instructions after setup.

**Why:** The owner must understand exactly whose backup data is being inspected or removed.

## D.11 Notifications — `pages/Notifications.vue`, `components/PushPanel.vue`

**Priority: Critical**

- Invalidate stale push previews immediately.
- Keep the current dry-run audience calculation.
- Show the environment, app, audience and calculated recipient count in final confirmation.
- Preserve password requirements for non-installation audiences.
- Explain the difference between accepted, failed and removed devices.
- Make the chunked Continue workflow highly visible while a send is underway.
- Correct the global `aside` CSS conflict.
- Include message title and app in withdrawal confirmation.

**Why:** A notification cannot be recalled after delivery.

## D.12 Feedback — `pages/Feedback.vue`, `feedback.ts`

**Priority: High**

- Scope filters and ticket state to the current environment.
- Include app filters in empty-state detection and Clear filters.
- Keep the existing inbox, ticket details, reply history and triage controls.
- Distinguish reply submission from internal notes.
- Present attachment state and unread counts consistently.
- Label the export as the first 50 matching tickets before the user starts it.

**Why:** The owner needs confidence that replies and updates apply to the intended application's user.

## D.13 Email — `pages/Email.vue`

**Priority: Medium**

- Separate app configuration, templates and delivery history.
- Display usage and quota together.
- Keep Accepted and Delivered terminology distinct.
- Explain that delivery confirmation depends on the Resend webhook.
- Link credential setup directly to Providers.
- Keep SMTP configuration accurately described as server-managed.
- Make the current delivery-log filter explicit.

**Why:** Configuration problems and actual delivery failures require different troubleshooting actions.

## D.14 AI Gateway — `pages/Ai.vue`

**Priority: Medium**

- Group model routing and usage into separate local sections.
- Show provider readiness beside each route.
- Display the associated app's AI request and budget limits.
- Keep pricing units consistent and clearly distinguish input from output.
- Preserve estimated-cost terminology.
- Explain any missing `ai.use` permission or necessary license condition.

**Why:** Developers can understand routing and financial limits without navigating between three screens.

## D.15 Providers — `pages/Providers.vue`

**Priority: High**

Use one technical inventory table.

```text
Provider | Purpose | Configuration | Last updated | Actions
```

- Keep configuration and enablement as separate concepts.
- Use “Validate FCM credentials” for the existing `push-test` action.
- Explain that validation does not deliver a notification.
- Show downstream service links for each connector.
- Make credential replacement consequences explicit.
- Preserve masked inputs and the current rule that stored secrets are never displayed.

**Why:** The current configured status does not establish that a provider can successfully deliver its service.

## D.16 Analytics and crashes — `pages/Analytics.vue`

**Priority: High**

Recommended local navigation:

```text
Usage | Events and retention | Crashes | Compare environments
```

- Keep the UTC range and applied app filter visible.
- Place custom-event pagination beneath its own table.
- Separate measured installation counts from estimates.
- Retain the existing retention and funnel tools.
- Surface crash groups independently of analytics report filters.
- Show the latest 50 crash groups and existing stack details.
- Keep environment comparison clearly labelled as all apps in the selected project.

A simple daily requests trend may be useful because the backend already returns daily values. Retain the underlying table for precise inspection.

**Why:** Developers can distinguish product behavior, API consumption and runtime failures.

## D.17 Usage and disk — `pages/Usage.vue`, `components/StorageBudgetCard.vue`

**Priority: High**

Rename the navigation destination **Hosting and disk**.

- Keep its all-project scope explicit.
- Distinguish measured platform storage, external usage and owner-entered hosting quota.
- Keep R2 outside local hosting totals.
- Preserve partial-measurement and estimate warnings.
- Label measurement freshness.
- Distinguish the hosting quota from the storage budget enforced for app files.
- Simplify the large category and app tables on phones.

**Why:** PHP cannot determine the hosting plan's disk quota. The UI must avoid implying automatic knowledge of that value.

## D.18 Activity, recovery and monitoring — `pages/Activity.vue`

**Priority: High**

- Make audit history the primary Activity view.
- Preserve existing text filtering and cursor-based Older behavior.
- Keep the active filter and loaded-result count visible.
- Prevent appending results from another filter when the input changes.
- Distinguish owner-level audit actions where identifiable.
- Give environment backups a clearly labelled destination.
- Present store-specific restore information and exclusions before confirmation.
- Preserve checksum-verified downloads and the paused-environment requirement.

The existing `health` and Overview responses also supply `operations` data documented in `docs/API.md`. A compact diagnostics section can display:

- Console failures.
- Lock waits and timeouts.
- SQLite contention.
- Latest sync purge run and success.
- Latest offsite backup run and success.
- Failed or stale job status.

Label counter lifetime accurately. These are best-effort accumulated counters, not a complete monitoring history.

**Why:** This exposes valuable existing diagnostics without inventing a log explorer or unsupported monitoring API.

## D.19 Settings — `pages/Settings.vue`

**Priority: High**

Organize the page into:

```text
General
  Environment identity
  Description

Services
  Remote Config
  Authentication
  Database
  Storage
  Licenses

Authentication
  Registration policy

Storage
  Local file quota

Danger zone
  Pause environment
  Move environment to Trash
  Move project to Trash
```

- Disable Save when no changes exist.
- Preserve review of service removal and quota changes.
- Move registration management out of the destructive-action group.
- Identify the distinction between environment settings and project-wide Trash actions.
- Surface owner-wide alert configuration through the owner menu.
- Keep recovery accessible after the final environment is removed.

**Why:** Routine configuration should remain easy to find while destructive operations remain deliberate.

## D.20 Login and owner account — `pages/Login.vue`, `components/Relogin.vue`, `components/OwnerSessions.vue`

**Priority: Medium**

- Preserve the compact sign-in form and one-time-code input.
- Keep the current remember-device behavior.
- Retain the session-expiration dialog and its explicit non-replay behavior.
- Give Sessions a direct entry in the account menu.
- Preserve client-address diagnostics.
- Use consistent wording for current session, end session and sign out everywhere.
- Keep brief, actionable error text and copyable codes.

**Why:** Account recovery and session management should be accessible regardless of the selected project.

---

# E. Component architecture and reuse strategy

## Recommended structure

```text
src/
  Shell.vue
  main.ts
  api.ts
  labels.ts
  messages.ts
  format.ts
  theme.ts

  components/
    Dialog.vue
    Grid.vue
    Scopes.vue
    ScopePicker.vue
    CommandPalette.vue
    SecretDialog.vue
    AddAppWizard.vue
    ConfigFiles.vue
    SdkSnippets.vue
    OwnerSessions.vue
    PushPanel.vue
    StorageBudgetCard.vue
    TrashPanel.vue

    ui/
      Button.vue
      Field.vue
      Badge.vue
      InlineBanner.vue
      EmptyState.vue
      Skeleton.vue
      Toast.vue
      Sheet.vue
      CodeSnippet.vue
      Icon.vue

  pages/
    Existing page components

  Existing feature modules
    feedback.ts
    push.ts
    sync.ts
    appBackup.ts
    disk.ts
    storageBudget.ts
    cloudConfig.ts
```

This structure is already close to what is needed.

## E.1 Small additions worth making

| Addition | Responsibility | Why |
|---|---|---|
| `PageHeader.vue` | Title, optional scope, primary action and help | Removes repetitive page-header variations. |
| `PageTabs.vue` | Consistent route-based subsection navigation | Replaces competing `.linkbar` and `.tabs` conventions. |
| `ServiceState.vue` | Disabled, missing prerequisite and configuration guidance | Explains service dependencies consistently. |
| `useClipboard.ts` | Copy success, failure and fallback | Removes silent clipboard failures. |
| `useDirtyForm.ts` | Unsaved-change protection | Reuses existing dirty-state calculations. |
| Small navigation metadata module | Shared page titles, grouping and search aliases | Prevents route and sidebar drift. |

Only introduce these when at least two real consumers need them.

## E.2 Improve existing components additively

### `components/Grid.vue`

Recommended optional capabilities:

- `rowKey`
- Explicit column type information.
- Numeric alignment.
- Copy behavior defined by the consumer.
- Resource-specific accessible action labels.
- `filtered` or equivalent empty-state information.
- Expandable secondary fields.
- Optional details slot.

Retain current `rows`, `headers`, `cells`, `inline`, `secondary` and existing slots.

Header-text regular expressions should remain a compatibility fallback during migration. A heading translation or terminology improvement should never silently change technical cell behavior.

### `components/Dialog.vue`

Recommended optional capabilities:

- Explicit resource context.
- Submit-disabled reason.
- Local submit error handling.
- Unsaved input protection for appropriate editors.
- Consistent focus restoration after contextual menu actions.

Preserve typed confirmation, danger tone, password support and submit handling.

### `components/Scopes.vue`

- Group scopes by service.
- Explain server-only and public-only restrictions.
- Show the selected scope count.
- Preserve presets and their existing disabled-state guidance.

This improves comprehension without changing permission semantics.

### `components/ui/Field.vue`

Expose optional IDs for hints and validation messages or provide them through a small scoped slot.

Connect invalid controls with `aria-invalid` and `aria-describedby`.

This makes errors comprehensible to keyboard and assistive-technology users.

## E.3 API state improvements

Retain the existing `request()`, `run()`, `change()` and `refresh()` exports.

Recommended internal improvements:

1. Extend the request-generation approach already used by `refresh()` to feature-specific reads.
2. Bind loaded feature data to the complete resource context.
3. Separate operation failures from optional background-check failures.
4. Preserve successful write information when subsequent refresh fails.
5. Keep feature-specific loading states local.
6. Avoid clearing unrelated errors when opening secondary dialogs.
7. Normalize optional response fields while preserving an explicit distinction between unavailable and empty data where necessary.

No Pinia, external query library or replacement networking abstraction is required.

## E.4 Accessibility and interaction feedback

| Where | Recommendation | Benefit |
|---|---|---|
| `components/Grid.vue` | Name actions using the resource, such as “Actions for desktop-app.” | Screen-reader users can identify the affected row. |
| `components/Grid.vue` | Restore focus to the row action trigger after closing a contextual dialog. | Keyboard users retain their position. |
| `components/CommandPalette.vue` | Scroll the active option into view and prevent opening over protected dialogs. | Keyboard navigation remains understandable and secrets stay protected. |
| `components/ErrorChip.vue` | Expose the actual error code in the accessible name and report copy failure. | Error investigation works without relying on sight or clipboard success. |
| `components/ui/Toast.vue` | Keep important errors and irreversible outcomes available beyond toast duration. | Critical information is not lost after a few seconds. |
| `components/SecretDialog.vue` | Display the full affected resource context and preserve acknowledgment. | One-time credentials are associated with the correct destination. |
| `Shell.vue` | Preserve the skip link and route-focus behavior, including focus visibility. | Keyboard navigation remains efficient. |
| `style.css`, `ui.css`, `firebase.css` | Recheck contrast, focus outlines and motion reduction in every theme. | Visual accessibility remains consistent through consolidation. |

---

# F. Mobile and responsive plan

## F.1 Breakpoint strategy

Retain the principal existing boundaries.

| Width | Recommended layout |
|---|---|
| 320–419px | Minimal header, compact scope selector, single-column forms, compact resource summaries |
| 420–630px | Phone layout with expandable resource details |
| 631–760px | Compact tables where practical, single-column complex forms |
| 761–1023px | Tablet layout with compact toolbars and optional two-column forms |
| 1024px and above | Persistent sidebar, standard tables and centered workspace |
| 1280px and above | Full operational layout with restrained maximum content width |
| Height below 480px | Avoid sticky controls that obstruct keyboard or landscape content |

## F.2 Mobile header

```text
[Menu]  Project name                  [Search] [Owner]
        Production

─────────────────────────────────────────────────────
API keys                              [Create key]
```

Retain the dedicated production warning treatment, but ensure the project and environment remain legible.

A global refresh action can remain available where space permits. Page-specific refresh controls can cover narrower layouts.

## F.3 Mobile navigation

Recommended quick destinations:

```text
Overview   Apps   Config   Activity   More
```

This is a design recommendation based on common integration and operational workflows. The existing Keys shortcut may remain preferable if actual owner usage shows frequent credential management.

Keep all destinations available through More.

## F.4 Mobile tables

Example for API keys:

```text
Official Android key                  In use

App        mobile
Type       Public
Last used  Today

[Details]                         [Actions]
```

Expanded:

```text
Key ID       ab12cd34ef567890     [Copy]

Scopes
  config.read
  flags.read
  licenses.use

Last recorded use
  Dec 23, 2026, 13:42 GMT+2
```

The compact row makes comparison possible. The expanded details retain the information currently hidden by `.secondary`.

## F.5 Mobile forms

- Keep one-column layout for complex settings.
- Use appropriate numeric input modes.
- Avoid multiple long control groups on one screen.
- Keep optional advanced configuration collapsed.
- Preserve entered content when validation fails.
- Prevent the keyboard from covering Save or confirmation fields.
- Maintain safe-area spacing.
- Make long dialogs independently scrollable.
- Keep destructive confirmations readable without relying on hover or tooltips.

These changes directly support administration from the owner's Android phone.

---

# G. Prioritized roadmap

## Critical — Correctness and operational safety

| Work | Files | Completion criterion |
|---|---|---|
| Correct key rotation metadata | `pages/Keys.vue`, `api.ts`, `components/ConfigFiles.vue` | Rotating a key for app B always generates configuration for B. |
| Isolate feature state | `sync.ts`, `appBackup.ts`, `feedback.ts`, `push.ts` | Old results cannot populate a different environment or app. |
| Fix server-only registration | `components/AddAppWizard.vue` | Successful registration completes without requiring a returned public key. |
| Correct Sync default editing | `pages/Sync.vue`, `sync.ts` | The editor distinguishes environment defaults from effective app values. |
| Invalidate stale push previews | `components/PushPanel.vue`, `push.ts` | Submission requires a preview matching the current context and audience. |
| Restore access to Trash | `Shell.vue`, `main.ts`, `components/TrashPanel.vue` | Recovery remains available with zero live environments. |
| Correct mutation and refresh feedback | `api.ts`, `components/Dialog.vue` | Successful writes and failed reads are reported separately. |
| Surface local validation failures | `pages/Database.vue`, `pages/Config.vue` | Invalid JSON always produces an actionable inline error. |

**Why first:** These issues can produce incorrect configuration, unintended actions, misleading operational feedback or inaccessible recovery.

## High — Information architecture and developer workflows

1. Reorganize the sidebar and owner menu.
2. Standardize resource selection.
3. Simplify Overview.
4. Introduce explicit service readiness guidance.
5. Unify app registration, credentials and SDK setup.
6. Improve app usage and quota visibility.
7. Correct Analytics pagination and crash scope.
8. Improve search and filtering.
9. Introduce dirty-form protection.
10. Expose supported database index controls.
11. Standardize mobile access to hidden table information.
12. Surface existing server operations diagnostics.

**Why:** These changes reduce the number of pages and interactions required for everyday work.

## Medium — Design system and consistency

1. Consolidate CSS tokens and component styles.
2. Unify page headings and tabs.
3. Standardize buttons, forms and tables.
4. Improve empty, loading and error states.
5. Consolidate copy and code-display behavior.
6. Improve accessible names and focus restoration.
7. Refine Analytics and Hosting visualizations.
8. Standardize date, currency, quota and identifier presentation.

**Why:** Consistency lowers cognitive effort and reduces the cost of future development.

## Low — Refinement

1. Remove proven-unused legacy CSS.
2. Improve contextual help and technical copy.
3. Refine icon geometry and sizing.
4. Improve search aliases and recent-destination behavior.
5. Adjust default mobile shortcuts using actual owner feedback.
6. Add small convenience filters and locally supported sorting.

**Why:** These changes improve polish after the operational workflows are reliable.

## Planned features — Backend-dependent

The following four features should remain explicitly pending.

| Planned feature | Current backend finding | Future UI placement |
|---|---|---|
| Delete a revoked API key | `Projects.php::apply()` supports issue, rotate, revoke and key-label. No revoked-key deletion action was found. | `pages/Keys.vue`, revoked-key actions |
| Unlimited daily API requests | `Platform.php::saveApp()` requires daily requests between 1 and 1,000,000. | `pages/Apps.vue`, daily limits |
| Delete an active app in one step | `AppLifecycle.php` requires archival before `app-delete`. | `pages/Apps.vue`, lifecycle actions |
| End-to-end provider testing | Existing `push-test` validates FCM credentials. The requested email delivery, R2 round-trip and AI prompt tests are unavailable. | `pages/Providers.vue`, provider actions |

Do not expose working controls for these features until the corresponding contracts exist.

In particular:

- Never interpret zero daily requests as Unlimited.
- Never simulate active-app deletion through an undisclosed chain of destructive operations.
- Never present configured provider credentials as a successful end-to-end service test.

---

# H. Testing and visual verification strategy

## H.1 Existing automated coverage

The current harness in `panel.almhdy24.com/test/ui/run.mjs` is a strong low-resource testing foundation.

It already covers areas including:

- SSR rendering across page fixtures.
- Hostile and malformed data.
- English interface text.
- Arabic and mixed-direction content.
- Zero-limit semantics.
- Error-code mapping.
- Formatting helpers.
- Theme tokens and icon geometry.
- Push notification states.
- App registration and configuration generation.
- Feedback and app backups.
- Environment backups.
- API key labels and activity.
- Private data-store scope.
- Analytics insights.

The existing `.github/workflows/ci.yml` also runs the panel's type checking, build and SSR harness.

Preserve these checks.

## H.2 Important testing gaps

SSR rendering does not establish:

- Interactive navigation correctness.
- Request ordering.
- Focus restoration.
- Actual responsive layout.
- Browser keyboard behavior.
- Clipboard permissions.
- CSS cascade outcomes.
- Successful form submissions.
- Modal positioning.
- Touch interaction behavior.

The harness constructs its own memory router, so production routing guards in `main.ts` also require additional targeted coverage.

## H.3 Recommended inexpensive automated tests

| Test | Scenario | Expected result |
|---|---|---|
| Key rotation identity | Rotate app B's public key while app A is the form default | Generated config identifies B. |
| Server registration | Register with only `mail.send` or `licenses.manage` | Registration succeeds without a public secret. |
| Context race | Resolve an old environment's request after switching environments | The old response is ignored. |
| Same-slug race | Use the same app slug in Test and Production | Data remains isolated. |
| Push preview | Change audience after a successful dry run | Send becomes unavailable pending the new result. |
| Sync overrides | Effective value differs from published default | Editor initializes from the intended default. |
| Last environment | Move the final environment to Trash | Welcome provides recovery. |
| Invalid JSON | Enter malformed targeting rules or document content | Visible field error and preserved input. |
| Refresh failure | Successful write followed by failed view request | Saved outcome and stale data are distinguished. |
| Search result | Select a user search from the palette | Authentication receives the search term. |
| Pagination | Provide 50 events and a different number of daily rows | Event range and navigation are accurate. |
| Disabled service | Data exists while runtime service is disabled | UI explains runtime availability accurately. |
| Mobile detail parity | Mark scopes or sharing fields secondary | Accessible details still contain the hidden values. |
| Provider validation | Render every provider state | Only supported validation actions appear. |
| Quotas | Exercise zero, near-limit, at-limit and over-limit values | No false Unlimited state appears. |
| Operations | Missing, stale, failed and successful job data | Diagnostics distinguish each condition. |

Use pure TypeScript helpers and mocked request responses for state-transition tests. The existing Vite SSR loader can support these without a browser.

## H.4 Verification commands for future implementation

Run individually inside `panel.almhdy24.com/`, using already available dependencies locally.

```sh
npm run check
```

```sh
node test/ui/run.mjs
```

```sh
npm run build
```

Use the existing CI workflow for clean dependency installation and independent build verification.

For style changes, retain the existing token and hard-coded color checks. Update their assumptions alongside any deliberate CSS consolidation.

## H.5 Manual visual verification checklist

These checks belong in a future implementation handoff. They have not been written into repository files during this audit.

### Viewports

- [ ] 320px narrow phone.
- [ ] 360px Android phone.
- [ ] 393px Android phone.
- [ ] 412px larger phone.
- [ ] 630px and 631px table-layout boundary.
- [ ] 768px tablet.
- [ ] 1023px and 1024px navigation boundary.
- [ ] 1366px desktop.
- [ ] Short landscape viewport with keyboard open.

### Appearance

- [ ] Light, dark and system theme.
- [ ] Comfortable and compact density.
- [ ] Test, Dev, Production and custom environments.
- [ ] Long project and app names.
- [ ] Arabic names mixed with English identifiers.
- [ ] Long API key IDs, hashes and JSON.
- [ ] Increased text size and browser zoom.
- [ ] Reduced motion.

### Operational workflows

- [ ] Register a public app and save its configuration.
- [ ] Register a server-only app.
- [ ] Issue and rotate keys for two different apps.
- [ ] Switch between environments sharing the same app slug.
- [ ] Review draft configuration and publish.
- [ ] Inspect private and shared authentication stores.
- [ ] Edit Sync defaults with targeting rules present.
- [ ] Review push audience counts before sending.
- [ ] Recover a deleted environment using Trash.
- [ ] Confirm that each disabled service explains how to configure it.
- [ ] Verify account session expiration preserves appropriate form state.

### Accessibility

- [ ] Reach every primary operation using the keyboard.
- [ ] Close menus and dialogs using Escape.
- [ ] Return focus to the invoking control.
- [ ] Reach row details and copy actions without hover.
- [ ] Verify that validation errors are announced.
- [ ] Confirm that statuses remain understandable without color.
- [ ] Confirm that sticky headers and action bars do not obscure focused fields.

Use disposable local fixtures or a controlled non-production environment for future interaction testing. No browser automation is necessary on the owner's phone.

---

# Could not verify

- Actual rendered layouts, colors, spacing, clipping and typography.
- Browser-computed CSS specificity and final element dimensions.
- Real Android keyboard, safe-area, scrolling and touch behavior.
- Screen-reader announcements and keyboard focus restoration.
- Clipboard and download behavior in a real browser.
- Runtime reproduction of the identified asynchronous state and key-rotation issues.
- Current automated test results, build success or CI status. The harness and workflow were inspected but not executed.
- Production configuration, live credentials, actual provider connectivity or real user data.
- Current external Firebase, Google Cloud Console and Google Play Console interfaces. The comparison is conceptual and offline.
- The behavior of the four planned backend-dependent features.

All recommendations are based on repository source inspection. No files, documentation, dependencies, commits or production systems were changed.