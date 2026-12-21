# Storage limits: what each number protects

Written for the owner. "Before" line numbers are from `audit/fixes` at `19406cd` (the base of this work); "now" line numbers are in the `feat/storage-budget` tree. Summary: **the cap you ran into was 20 MiB, not 50 MiB, and there was no "two thirds" rule in the code.**

## 1. Where the limits are

| Limit | What it protects | Enforced by | What you see when it is hit |
|---|---|---|---|
| **Local file limit per app** (0 to 20 MiB before) | One app cannot fill the shared disk with files. | Console field `max="20"` (before: `panel.almhdy24.com/src/pages/Apps.vue:84`); API `Platform::number(... 'local_mb',0,20)` (before: `StoragePolicy.php:40`); table `CHECK(local_mb BETWEEN 0 AND 20)` (before: `platform.sql:46`, `control-mysql.sql:99`). Used at upload by `Data.php:38` and `:73` (before). | Saving the app: `invalid_limit`. Uploading past it: `quota` (HTTP 409). |
| **Environment quota** (1 to 20 MiB before) | Total of the files in one data store. | Console field `max="20"` (before: `Settings.vue:81`); API `$quota<=20` (before: `Projects.php:322`); upload check `Data.php:35` and `:70` (before). | `invalid_input` on save, `quota` (409) on upload, `below_usage` if you set it under current use. |
| **Per-file size**: 1 MiB | One request stays small; the file is held in memory and stored as a database BLOB. | `Data.php:26` (before). Feedback files `Feedback.php:23`, app backups `AppBackup.php:18` (5 MiB). | `too_large` (413). |
| **Data store ceiling**: 10,240 pages = 40 MiB | The SQLite file of an environment (documents, accounts **and** files together) cannot grow without bound. | `PRAGMA max_page_count=10240` (before: `Store.php:15`). | SQLite "database or disk is full": the API answers a generic `unavailable` (503), because the error is not mapped. |
| **R2 quota per app** (0 to 10,240 MiB) | Cloud files, separate from the disk. | `Platform.php:149` (before), `Objects.php:31`. | `quota` (409). |
| **PHP and web server** | `post_max_size` and `upload_max_filesize` are 50M, `memory_limit` 128M on your host (`AGENTS.md:44`). They are **not** the cap you hit: this is where the number 50 comes from, together with the list page size of 50 files (`Data.php:20`, before). | PHP | n/a |
| **Safety margin (new)** | Real free space on the server partition. | `StorageBudget::checkFree`, `StorageBudget.php:243`, called from `Data.php:34` and `:70`. | `disk_low` (HTTP 507). |

## 2. Why the cap was 20 MiB

No document or commit message gives a reason. The three numbers (console field, API check, SQL `CHECK`) were introduced together in the first commit of this repository, `b15bfba` "repo: capture local source and handoff baseline" (`git log -S"BETWEEN 0 AND 20"`). The only written trace is `SERVICES.md:30` ("up to 20 MiB of files"). The most likely reason is the third limit: the whole data store, files included, cannot pass 40 MiB (`Store.php:15`), so 20 MiB of files leaves room for documents and accounts. That is an inference, not a documented decision.

## 3. The "two thirds" rule

It does not exist anywhere in the code or the docs. I searched for `2/3`, `0.66`, `0.67`, `two thirds`, `reserve`, `headroom`, `ratio` and `share` in `api.almhdy24.com/app`, `panel.almhdy24.com/src` and `docs/`; the only matches are unrelated uses of the word "reserve" (`Meter::reserve` for daily request counters, reserved Trash names). `docs/DISK-USAGE.md` has an owner-entered quota with warning at 80 % and critical at 95 % (`Usage.vue`), nothing about a share for app files. The rule you remember is now implemented on purpose (section 5), with a default of 67 %.

## 4. What is counted

- **App file usage** (before: `Data.php:34` and `:69`): the sum of `files.bytes` in **one SQLite data store**. Documents, accounts, tokens and SQLite overhead are not counted, although they live in the same file.
- **Per store, not per project:** an environment has one shared store, and every app registered with private data has its own store (`<id>_<app>.sqlite`). The environment quota is checked **inside each store**, so the "project quota" applies per store.
- **Per app:** the app's own Local limit counts that app's files only (all files when data is private, files attributed to it when data is shared: `StoragePolicy::localUsage`).
- **Not counted anywhere:** database files themselves, backups, logs, code, mail and analytics tables. Backups are full copies of the shared data store: up to three plus one pre-restore copy are kept (`Projects.php:196`, `:391`, `:442`, before), so a store of 100 MiB can add 400 MiB of disk use that no quota check sees.
- **Real disk use** is only measured by Usage and disk (`DiskMeasurement.php`), on demand, with a 5 second budget, and cached.

## 5. The storage budget (new)

Off by default. While off, **every number above behaves exactly as before** (the same 20 MiB maximum, the same error codes).

Owner settings (Usage page, "Storage budget for app files"; stored in `storage_budget`, validated on the server in `StorageBudget::save`, `StorageBudget.php:168`):

| Setting | Meaning | Default |
|---|---|---|
| Use the budget | On or off. | off |
| Hosting quota (MiB) | You type it: shared hosting does not tell PHP (`AGENTS.md:50`). Empty means the quota already entered in Usage and disk. | none |
| Reserved space (MiB) | For database, backups, logs, code. Empty = automatic. If both exist the **larger** counts. | automatic |
| Share for app files (%) | How much of the rest may be app files. 10 to 90. | 67 (about two thirds) |
| Safety margin (MiB) | Uploads are refused when the partition would have less free space. 0 to 10,240. | 100 |

Formula (`StorageBudget::calc`, `StorageBudget.php:94`):

```
automatic reserve = ceil( (database + mail + analytics + logs + system + max(backups, 4 x (files + database))) x 1.10 ) + external usage you entered
reserved          = max(your reserve, automatic reserve)
pool              = floor( (quota - reserved) x share / 100 )                 MiB for all app files
maximum for an app = pool - (sum of the Local limits already granted to the other apps)
environment quota maximum = pool
```

Example, quota 2048 MiB, reserved 200 MiB, share 67 %: pool = floor(1848 x 0.67) = **1238 MiB**. With one other app granted 100 MiB, this app may be given up to 1138 MiB. The same numbers with a 1 GiB quota: floor((1024-200) x 0.67) = 552 MiB.

Rules the server applies (`StoragePolicy.php:40-52`, `Projects.php:328`):
- A new limit above the computed maximum is refused with `budget_max` (409), whatever the console sent.
- The value an app already has can always be kept or lowered, even if the budget later shrinks; stored limits are never changed by changing the budget.
- Limits above 20 MiB are kept in the new table `app_local_limit` and `app_storage` keeps 20, so the old `CHECK` and any old code stay valid. Dropping the new tables returns every app to at most 20 MiB (documented rollback).
- If the budget is on but there is no quota, or no measurement and no reserve, the maximum stays 20 and the console says why.
- Uploads: `Data::put` and uploads are atomic per store (`BEGIN IMMEDIATE`), so parallel uploads cannot overshoot a store (tested with 8 parallel processes). The guarantee across stores comes from the sum of granted limits staying inside the pool.
- The data-store ceiling is raised to `pool + 40 MiB` per request while the budget is on (`StorageBudget::apply`, `Store.php:18`), so a larger limit is not silently capped by SQLite at 40 MiB.
- The admin view shows real partition free space (`disk_free_space`); on shared hosting that is the whole server partition, **not your quota**, so it is a warning light, not a measurement of your plan.

## 6. Inconsistencies found

1. **Console wording:** "Local also counts against the project quota" (before: `Apps.vue:90`) was true only per data store, and was cut off in your screenshot. The full old sentence was: "There is no automatic fallback on failure. Local also counts against the project quota. R2 needs a provider." It is replaced by a longer accurate text (`storageBudget.ts`, `localHint`).
2. **Three places held the number 20** (console, API, SQL `CHECK`) and the SQL one cannot be edited in place on an existing database. Handled by the side table.
3. **The 40 MiB data-store ceiling is separate** from the quota and ends in a generic 503 `unavailable`, which the SDK treats as retryable although it is permanent. Not changed here.
4. **The `quota` error message in the console** (`messages.ts`) talks about backup quotas, although the same code is returned for file uploads. Not changed here.
5. **Defaults differ:** a legacy app row defaults to 20 MiB (`StoragePolicy.php:23`), the Add app wizard uses 5 MiB, the SDK has no default.
6. **Backups are invisible to every quota** and can multiply disk use up to five times for the shared store (section 4). The budget reserve assumes four copies of the current data; if you fill the pool with files, the backups can still pass your hosting quota. The console warns (`backups_headroom`); the real fix is keeping large files on R2.
7. **Per-environment quota is not summed:** the total across environments is bounded through the apps' Local limits, not through environment quotas. Files uploaded from the console with no app are bounded by the environment quota only.

## 7. Migration and rollback

- SQLite console database: nothing to run; the two tables are created the first time you save the budget.
- MySQL/MariaDB: import `app/Cloud/migrations/2026-12-22-storage-budget.mysql.sql` (two `CREATE TABLE IF NOT EXISTS`). Until then the console behaves as before and saving the budget answers `budget_schema_outdated`.
- Rollback: `migrations/2026-12-22-storage-budget.rollback.mysql.sql` (read its warning first). Apps with limits above 20 MiB fall back to 20.

## 8. Tests

`php test/storage-budget.php` (calculation, boundaries, several apps, ratio and quota changes, backups counted, server-side maximum, rollback, margin, data-store ceiling, concurrency), `php test/migrations.php`, and the console checks in `node panel.almhdy24.com/test/ui/run.mjs`.
