# Disk usage tracking: spec for Codex

Goal: the owner can see, in the console, how much disk the platform uses **overall** and **per app**, split by what uses it (database, files, email, analytics, backups, logs), with a trend and early warnings. Personal use: accuracy within a few percent is fine, but every number must say whether it is measured or estimated.

## Hosting constraints that shape the design

(from `AGENTS.md`, Plesk PHP settings)

- PHP **cannot read the hosting quota**. `disk_free_space()` / `disk_total_space()` report the server partition shared with other customers, so they are informational only. The "overall budget" is a number the **owner enters** (their plan size, read from the Plesk dashboard).
- Hosting **mailboxes** and other sites in the subscription are invisible to PHP. Provide an owner-entered `external_mb` ("استخدام آخر: صناديق البريد ومواقع أخرى") that is added to the total.
- `exec`, `shell_exec`, `popen`, `proc_open`, `system`, `passthru` are disabled: no `du`. Measure with PHP only (`SplFileInfo`, `RecursiveDirectoryIterator`, SQLite queries).
- `open_basedir` is the webspace plus tmp. Only touch paths inside the platform's own storage directories.
- `max_execution_time` is 30s and `memory_limit` 128M. Walk only the platform's own known directories (never the whole webspace), use a **time budget of 5 seconds**, stream with iterators, and return `partial: true` if the budget is hit.
- No cron/worker exists. Measure **lazily** (when the owner opens the page) and cache.
- R2 objects are **not local disk**. Report them separately and never add them to the local total.

## What to measure

Categories (stable keys used in the API and UI; Arabic labels in the UI):

| key | Arabic | Source | Method |
|---|---|---|---|
| `database` | قواعد البيانات | each environment's SQLite data file (documents, indexes, sessions) plus the registry file | file size; per-app share via `dbstat` if available, otherwise sum of row payload lengths per app (estimate) |
| `files` | الملفات المحلية | images/uploads stored locally | file size sum; per-app via the files table (`SUM(bytes)` grouped by app); R2 reported separately |
| `mail` | البريد | delivery log, templates, suppression list, queued messages | sum of row payload lengths of the email tables per app (estimate) |
| `analytics` | التحليلات | events and usage tables | per-app row-length sums (estimate) |
| `backups` | النسخ الاحتياطية | snapshot files and backup directories | file size |
| `logs` | السجلات | audit tables and any log files the platform writes | file size / row-length sums |
| `system` | النظام | registry, settings, anything not attributable | file size, remainder |

Rules:

- SQLite files: use the file size on disk (includes free pages). For attribution inside a file, try `SELECT SUM(pgsize) FROM dbstat WHERE name = ?` guarded by try/catch (the `dbstat` virtual table is compile-time optional); if unavailable, fall back to row-length sums and mark that category `estimate: true`.
- Per-app attribution: if the schema keeps one file per app, it is just the file size. If apps share a file and rows carry an app column, group by it. Whatever is not attributable goes to `system` or an `unattributed` bucket per project; the sum of buckets must equal the file size within rounding (unit-test this invariant).
- Locate the owner action dispatcher by grepping the API for the existing `view` action; follow its conventions (auth, owner pin, rate limits, JSON shape, error codes). Do not invent a parallel mechanism.

## API

Two owner actions, same conventions as the existing ones.

`owner/disk`: read.

Request: `{ "project"?, "env"?, "refresh"?: boolean }`. `refresh` re-measures if the cached snapshot is older than 60 seconds, otherwise returns the cache (never run two measurements concurrently; use the same lock approach the platform already uses for SQLite writes).

Response (shape, not final naming; keep the platform's `ok` convention):

```json
{
  "ok": true,
  "measured_at": 1766140000,
  "duration_ms": 420,
  "partial": false,
  "settings": { "budget_mb": 10240, "external_mb": 300, "warn_pct": 80, "crit_pct": 95 },
  "total_bytes": 123456789,
  "partition": { "free_bytes": null, "total_bytes": null },
  "categories": [ { "key": "database", "bytes": 100, "estimate": false } ],
  "projects": [
    {
      "project": "waraqatak", "env": "prod", "bytes": 100,
      "by_category": { "database": 60, "files": 30, "mail": 5, "analytics": 3, "backups": 2 },
      "apps": [ { "slug": "waraqatak-android", "bytes": 80, "by_category": { }, "quota_mb": 10, "estimate": ["mail"] } ],
      "unattributed_bytes": 20
    }
  ],
  "remote": [ { "app": "waraqatak-android", "bytes": 0, "files": 0 } ],
  "history": [ { "day": "2026-12-18", "bytes": 120000000 } ]
}
```

`owner/disk-settings`: write `budget_mb` (1 to 1048576), `external_mb` (0 to 1048576), `warn_pct` (50 to 99), `crit_pct` (warn+1 to 100). Store in the registry settings. Validate server-side; use the platform's existing version/stale mechanism if settings already have one. Audit-log the change.

Security and privacy of the response:
- Owner-only, same gate as the rest of the owner API.
- Never return absolute filesystem paths, file names or per-file listings. Only logical names (project, env, app slug, category).
- Include `partition` values only if `disk_free_space` succeeds inside `open_basedir`; otherwise `null`.

History: table `disk_history(day TEXT PRIMARY KEY, bytes INTEGER)` in the registry. Upsert today's total at most once per measurement; keep the last 90 days (prune on write). This gives a trend without a cron.

Caching: store the last full snapshot (JSON) in the registry with `measured_at`. A request without `refresh` returns it immediately. If there is no snapshot yet, measure once.

Failure behaviour: an unreadable directory or locked database must not fail the whole call. Return what was measured, set `partial: true`, and list affected categories in `errors: ["database"]`.

Add error codes with Arabic messages in `messages.ts` (for example `invalid_budget`, `disk_busy`).

## Console: `pages/Usage.vue` (route `usage`, title "المساحة والاستهلاك", group الإدارة)

Layout (desktop; on phones stack and use cards):

```
المساحة والاستهلاك                                     [قياس الآن]  آخر قياس 12:50 · 0.4 ث
+--------------------------------------------------------------------------------+
| الاستخدام الكلي   4.2 GiB من 10 GiB (42%)   [=========-----------------]        |
| منها: قياس مباشر 3.9 GiB · استخدام آخر (يدوي) 0.3 GiB      [تعديل الميزانية]    |
+--------------------------------------------------------------------------------+
| حسب النوع:  [database ████████][files ████][mail █][analytics ▌][backups ██]   |
| (legend with bytes and %; estimate marked "تقديري")                             |
+--------------------------------------------------------------------------------+
| حسب التطبيق (جدول)                                                              |
| التطبيق | قاعدة البيانات | الملفات | البريد | التحليلات | الإجمالي | الحصة        |
+--------------------------------------------------------------------------------+
| الاتجاه آخر 30 يوماً (خط بسيط)        | R2 (خارج القرص): الاستخدام لكل تطبيق     |
+--------------------------------------------------------------------------------+
```

Requirements:
- Stacked bar per category and a per-app table. Sort by total descending. Each cell shows `formatBytes`. Cells computed from estimates carry a "~" and a tooltip/legend note "تقديري".
- Overall meter uses the budget; colours follow the Overview rules (warn at `warn_pct`, danger at `crit_pct`); show the percent as text too.
- Show the partition free space only as a muted footnote ("مساحة الخادم المشتركة، للعلم فقط") and only when present. Never present it as the quota.
- Budget dialog: two numeric fields (MiB or GiB selector), `tone` default, no password. Validate before sending.
- `partial: true` shows a warning row: "القياس غير مكتمل: انتهت المهلة".
- Trend: inline SVG polyline from `history`, no chart library. Provide a text alternative (min, max, last).
- A per-app **quota column** shows `local_mb`/`storage_mb` already present on `App` next to measured usage so over-quota apps stand out.
- Add attention rows to Overview (see `UI-REDESIGN.md` phase 4) from `owner/disk`, but fetch it lazily: do not make the Overview wait for the measurement; render the cached value if present, otherwise skip the row.

## Tests (keep them light)

- Unit: category sums equal file size for a seeded multi-app SQLite fixture (invariant above).
- Unit: time budget returns `partial: true` rather than throwing when exceeded (inject a fake clock).
- Unit: `owner/disk-settings` validation bounds; unauthenticated call rejected.
- Unit: response contains no absolute paths (assert no `/` path prefixes from the storage root in the JSON string).
- Panel: `npm run check` and `npm run build`. No browser tests locally; add the visual checks to the owner's manual list in `HANDOFF.md`.

## Not in this task

Per-file browsing, automatic cleanup, deleting data from this page, email/Telegram alerts, reading Plesk quota, measuring hosting mailboxes.
