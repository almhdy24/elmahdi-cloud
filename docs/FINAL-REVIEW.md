# Final review (branch `final-review`, from `ui-polish`, baseline b15bfba)

Reviewer: Claude Code (independent). Method per claim: two independent checks, both recorded.

## Findings

| ID | Sev | Where | Evidence | Fix | Status |
|----|-----|-------|----------|-----|--------|
| F1 | P1 | `panel/src/api.ts` `request()` | A 200 reply whose body is JSON `null` (or any non-object) threw `Cannot read properties of null (reading 'ok')`, and `refresh()` stored that raw English text in `error`. Harness case "JSON null on 200" fails on the old code. | `request()` treats any non-object body as an empty envelope and requires `ok===true`; `refresh()` stores `friendly(e)` | fixed |
| F2 | P2 | `api.ts` `request()` | 429 ignored `Retry-After` (console said "wait a minute" whatever the server said); 5xx/413 from a proxy with an HTML body showed the generic text with a raw `HTTP 503` code. | status-to-code map; 429 prints the seconds from the header or `details.retry_after` | fixed |
| F3 | P2 | `panel/src/messages.ts` | 17 codes the owner routes can raise had no Arabic text (`unknown_project`, `unknown_key`, `unknown_revision`, `unknown_collection`, `invalid_flags`, `invalid_secret`, `store_missing`, `invalid_store`, `provider_*`, `curl_unavailable`, `mail_failed`, `too_large`, `disabled`...). The owner saw "تعذر تنفيذ الطلب" plus a raw code. | Arabic strings added; harness now scans the PHP sources and fails on a new code without a message (app-only codes are an explicit list) | fixed |
| F4 | P1 | `Resources.vue:49,56`, `Usage.vue:71`, `Overview.vue:32` (+`format.ts`) | The server treats a quota of 0 as "nothing allowed": `Data.php:38` (`local_mb`), `Objects.php:31` (`storage_mb`), `Meter::reserve` (`ai_daily`, `mail_daily`), and AI budget check `cost+estimate<=ai_budget`. The console printed `0` as "· بدون حد" (no limit), so an owner who left R2 at 0 MB saw "unlimited" while every upload failed with `quota`. Harness cases "zero quota on storage/objects" fail on the old code. | `formatQty`/`qtyBytes` get an optional `'blocked'` mode (additive) that prints "غير مسموح (الحد صفر)"; used for local, R2 and AI budget; the Apps form labels say "0 = معطّل" | fixed |
| F5 | P2 | `Projects.php` `handle` | `owner/health` resolved a project first, so on an empty control database (first run) it failed with `invalid_id`. `test/owner.php` now asserts it works with no project (failed before). | health handled before project resolution | fixed |
| F6 | P2 | `api.ts` `View.projects` | Typed as full `Project[]`; the API sends only `project,env,name` | type narrowed to a `Pick` | fixed |
