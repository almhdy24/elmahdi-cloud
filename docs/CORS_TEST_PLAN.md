# CORS test plan (fix/gateway-cors)

Run these before uploading the changed `Gateway.php`. Nothing here deploys anything.
The change: failed owner requests now carry the console's CORS headers (so the console shows the real error, such as
`store_missing`, instead of "could not reach the server"), and an owner preflight is answered before the database opens.

## Rules the change must keep

- The only origin ever echoed on an owner route is the console origin: `https://panel.almhdy24.com` (local preview: `http://127.0.0.1:8787`).
- `Access-Control-Allow-Origin` is never `*`. Both places that set it (`panelCors()` and `cors()` in `Gateway.php`) compare
  the request `Origin` to one fixed string and echo that string back.
- `Access-Control-Allow-Credentials: true` is only sent together with that exact origin.
- Another origin gets no `Access-Control-*` header on an error, and a 403 on a preflight.

## Setup

Local (preview server, as in `tools/gateway-smoke`):

```sh
API=http://127.0.0.1:8790
ORIGIN=http://127.0.0.1:8787
```

Production, only after the owner uploads the file:

```sh
API=https://api.almhdy24.com
ORIGIN=https://panel.almhdy24.com
```

`H` below prints only the status line and the CORS headers.

```sh
H() { curl -s -o /dev/null -D - "$@" | grep -iE '^(HTTP/|access-control-|vary|retry-after)'; }
```

## Tests

| # | Case | Command | Expected |
|---|---|---|---|
| 1 | Preflight, allowed origin | `H -X OPTIONS "$API/api/v1/owner/sessions" -H "Origin: $ORIGIN" -H 'Access-Control-Request-Method: POST'` | `204`; `Access-Control-Allow-Origin: $ORIGIN`; `Access-Control-Allow-Credentials: true`; `Vary: Origin` |
| 2 | Preflight, other origin | `H -X OPTIONS "$API/api/v1/owner/sessions" -H 'Origin: https://evil.example' -H 'Access-Control-Request-Method: POST'` | `403`; no `Access-Control-*` header |
| 3 | Preflight, no Origin header | `H -X OPTIONS "$API/api/v1/owner/sessions"` | `403`; no `Access-Control-*` header |
| 4 | Failed request, allowed origin, console header (credentials case) | `H -X POST "$API/api/v1/owner/sessions" -H "Origin: $ORIGIN" -H 'X-Cloud-Console: 1' -H 'Content-Type: application/json' -d '{}'` | status `>= 400`; `Access-Control-Allow-Origin: $ORIGIN`; `Access-Control-Allow-Credentials: true` |
| 5 | Failed request, other origin | `H -X POST "$API/api/v1/owner/sessions" -H 'Origin: https://evil.example' -H 'X-Cloud-Console: 1' -H 'Content-Type: application/json' -d '{}'` | status `>= 400`; no `Access-Control-*` header |
| 6 | Failed request, no Origin (curl, no credentials context) | `H -X POST "$API/api/v1/owner/sessions" -H 'X-Cloud-Console: 1' -H 'Content-Type: application/json' -d '{}'` | status `>= 400`; no `Access-Control-*` header |
| 7 | Origin that merely starts like the console | `H -X POST "$API/api/v1/owner/sessions" -H "Origin: $ORIGIN.evil.example" -H 'X-Cloud-Console: 1' -d '{}'` | no `Access-Control-*` header |
| 8 | Wildcard never appears | run 1 to 7 and pipe the output to `grep -c 'Allow-Origin: \*'` | `0` |
| 9 | Credentials never go with another origin | run 2, 5 and 7 and pipe to `grep -ci 'Allow-Credentials'` | `0` |
| 10 | Non-owner route unchanged | `H "$API/api/v1/projects/x/envs/y/config" -H 'Origin: https://evil.example'` | no `Access-Control-Allow-Credentials`; no `Allow-Origin` for the evil origin |
| 11 | Broken store still answers a preflight | stop or rename the store (local only), repeat test 1 | still `204` |

Test 4 is the one the console depends on: with the database missing or not imported it must return the real error code
(for example `store_missing`) **with** the CORS headers, so the browser lets the console read it.

## Automated version

`python3 tools/gateway-smoke sqlite` includes the same owner checks (preflight allowed, preflight other origin, failed
request with and without the console origin). It takes more than 280 s on this phone; run it on a machine with more memory
or in the background.

## Result log (fill in)

| Date | Target | Tests passed | Notes |
|---|---|---|---|
|  |  |  |  |
