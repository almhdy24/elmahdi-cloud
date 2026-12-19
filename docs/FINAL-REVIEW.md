# Final review (branch `final-review`, from `ui-polish`, baseline b15bfba)

Reviewer: Claude Code (independent). Method per claim: two independent checks, both recorded.

## Findings

| ID | Sev | Where | Evidence | Fix | Status |
|----|-----|-------|----------|-----|--------|
| F1 | P1 | `panel/src/api.ts` `request()` | A 200 reply whose body is JSON `null` (or any non-object) threw `Cannot read properties of null (reading 'ok')`, and `refresh()` stored that raw English text in `error`. Harness case "JSON null on 200" fails on the old code. | `request()` treats any non-object body as an empty envelope and requires `ok===true`; `refresh()` stores `friendly(e)` | fixed |
| F2 | P2 | `api.ts` `request()` | 429 ignored `Retry-After` (console said "wait a minute" whatever the server said); 5xx/413 from a proxy with an HTML body showed the generic text with a raw `HTTP 503` code. | status-to-code map; 429 prints the seconds from the header or `details.retry_after` | fixed |
| F3 | P2 | `panel/src/messages.ts` | 17 codes the owner routes can raise had no Arabic text (`unknown_project`, `unknown_key`, `unknown_revision`, `unknown_collection`, `invalid_flags`, `invalid_secret`, `store_missing`, `invalid_store`, `provider_*`, `curl_unavailable`, `mail_failed`, `too_large`, `disabled`...). The owner saw "تعذر تنفيذ الطلب" plus a raw code. | Arabic strings added; harness now scans the PHP sources and fails on a new code without a message (app-only codes are an explicit list) | fixed |
