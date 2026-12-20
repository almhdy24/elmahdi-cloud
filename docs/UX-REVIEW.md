# UX review (round 8)

Method: read templates, CSS and the SSR text of each page (`node test/ui/text.mjs <page> [fixture]` prints what a user sees). Nothing was opened in a browser, so every layout and contrast claim is from the stylesheet. Severity: S1 can mislead or lose work, S2 slows or confuses, S3 polish. All commits are on `main`, subject `panel: ...`.

## 1. First login on an empty install

| Finding | Sev | Result |
|---|---|---|
| Sign-in: after a failed attempt the spent one-time code stayed in the field, so the next try failed again with the same code. No hint what the code is. | S2 | Fixed: code cleared on failure, password kept, helper text under the field. Same for the session-expired dialog. (`Login.vue`, `Relogin.vue`) |
| Welcome guide said "start with prod", but New project defaults to `test`. Contradiction on the very first screen. | S2 | Fixed: guide now says test first, prod when ready. |
| Overview step "Issue a license" never completed: the overview payload carries no licenses, so the checklist could not reach "done" on installs with Licenses on. | S1 (silently wrong) | Fixed: the count comes from one extra optional read of the Licenses view; the step is hidden until it is known. |
| "2 Collection" on the Services list, raw provider ids (`r2`) in Health. | S3 | Fixed. |
| Add app wizard, key dialog, config file, first push, first feedback: read, wording matches the style guide. | | No change. |

## 2. Daily operations

| Finding | Sev | Result |
|---|---|---|
| "Needs attention" covered health, backup, storage, draft, disk but not feedback, push or licenses. | S2 | Added: unread feedback, failed push in the last 7 days, licenses expiring in 14 days. Each is its own optional read and a failure hides only its row. Limit: it needs the `feedback.write` / `push.register` scope on an enabled app / Licenses on. |
| Revoke and Rotate dialogs gave one line. | S2 | Both now state the consequence (stops at once, apps lose access, cannot be undone). |
| Restore dialog did not say which backup you were restoring; the Restore button was disabled with no reason. | S2 | Dialog description names the backup date and size; the button has a title. |
| Moving an environment to Trash had no way back except a trip to Settings, Trash. | S2 | Toast now has Undo (8 s). It restores every environment that was moved and opens its Overview. |
| Copy gave no feedback outside the button (table, error chip, code box). | S3 | A "Copied" toast was added (toast sits under a modal dialog, so dialogs keep their inline text). |
| Copy buttons were hidden in phone table cards, so a key ID or digest could not be copied on a phone. | S1 on phone | Fixed (36px target, shown). |
| Licenses and Analytics pages had Previous/Next with no position. | S3 | "Showing 26 to 50" added. Cursor pages (Database, Storage) have no total, so left as they are. |

## 3. Failure states

| State | Before | Result |
|---|---|---|
| API down, 429, 503, stale, session expired | Clear messages and a code chip; Relogin dialog; Retry. | No change. |
| `store_missing` | "The data file ... is missing". No next step. | Says: import `control-mysql.sql` in Plesk, Databases, phpMyAdmin, Import, or restore a backup. |
| `schema_outdated` | Pointed to a doc. | Names Plesk, phpMyAdmin, SQL tab and DEPLOY-PLESK step 3b; Settings, Trash now shows the ALTER statement in a copy box. |
| `not_initialized` | "database is not set up" (misleading, it is the owner file). | Reworded. |
| Offline | Requests failed one by one with "Could not reach the server". | Banner "You are offline"; on reconnect a toast and an automatic refresh. |
| Wrong password in a danger dialog | Error shown, password stayed typed, an unhandled promise rejection was logged. | Password cleared and refocused, rejection caught. Dialog stays open. |

## 4. Cross-cutting

| Area | Finding | Result |
|---|---|---|
| Scroll lock | Page scrolled behind open sheets on a phone. | `html:has(dialog[open]){overflow:hidden}`. |
| Help | No shortcut list. | Help lists search, Esc, environment switching. |
| Production visible everywhere | PROD band, amber chip in the bar and breadcrumb. | Already satisfied. |
| Navigation | 13+ sections grouped Build / Engage / Manage, palette with recents. | No change. |
| Typed confirmation | Prod-only for revoke, restore, settings; always for Trash and permanent delete. Consistent with the rule in UI-SYSTEM. | No change. Note: Revoke key asks no password (the API does not require one), Rotate does. |
| Pagination | Three styles (offset, cursor, Load more). | Only Licenses and Analytics changed (see above); unifying needs API cursors. |

## Ideas evaluated and not done

| Idea | Why not |
|---|---|
| Remember last tab per page | Landing on Trash or Sessions when you click Settings or Activity surprises more than it helps. The first tab is the safe default. |
| Saved filters per page | Only Feedback has filters. A stored filter hides new tickets and looks like an empty inbox. |
| Compact density default on phones | Compact shrinks rows below the 48px touch target. Comfortable stays the default. |
| Sticky page action bar on phones | Layout change that cannot be judged without a screen. Page head actions are already at the top and dialogs have a sticky action bar. |
| Skeletons matching each page | One generic skeleton is enough for a few apps; per-page skeletons are code churn. |
| "Learn how it works" with docs links | Already on every page with the text from `labels.ts`. |
| Bulk actions | No list in the console has a repeated, safe, cheap action. |
| Undo for key revoke or status changes | Revoke cannot be reversed by the API. Pause and resume are already one click. |

## API requests

1. Include `licenses` count (or `licenses_total`, `licenses_expiring`) in the `overview` view, so Overview does not make a second request.
2. A single `owner/inbox` action returning unread feedback, failed pushes in 7 days and expiring licenses would replace three reads.
3. Make Revoke key ask for the owner password like Rotate, or document why not.

## Not verified (needs a real browser)

Toast Undo layout at 360px, scroll lock on iOS and Android, copy button layout in phone cards, offline banner on a real network drop, focus return after a wrong password, dark theme contrast of the new toast action.
