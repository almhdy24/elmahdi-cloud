# License admin

A small admin panel for the licenses of your own apps, built on the license admin API of Elmahdi Cloud (`docs/API.md`, "License admin API"). It runs as its own Node.js app, so the secret server key stays on your server and never reaches a browser.

- Zero runtime dependencies: Node.js 20 or newer (built-ins, global `fetch`, `node:test`). Nothing to install.
- Pages: Overview, Licenses (filters, paging, detail, devices, events), Issue license, replacement code, Extend, Release device, Cancel code, Revoke (type the label or ID), Trials (reset by trial or by account), Users search.
- One owner, one password. English, left to right, light and dark, usable at 360 px wide.

## 1. Get the server key in the console

The admin API needs a **server key** (`ecs_...`) that holds the `licenses.manage` scope. That scope exists only on server keys. An app gets it in two steps (the app must hold the scope before a key can), then you create the key. Each step is checked against the console source (see "How this was verified" at the end).

1. **Project settings > Services:** tick **Licenses** and choose **Save changes**, then confirm in the review dialog. (Licenses stay off, and every license route answers `disabled`, until you do this. Tick **Authentication** too if you want account or combined licenses and the user search.)
2. **Apps:** register the app that will own the key, or open an existing one. Any app works; a platform of `server` is the natural fit. The *Add app* wizard hides server-only scopes, so then choose **Edit** on that app's row.
3. In the **Edit app** dialog, in the scope list tick **`licenses.manage`** ("Manage licenses and trials from a server (server keys only)"). Enter your console password and choose **Save changes**. Keep the app enabled.
4. **API keys > Create key:** pick the **App** from step 3, set **Key type** to **Server (secret)**, tick **`licenses.manage`** (it is the only license scope offered for a server key), enter your password and confirm.
5. Copy the `ecs_...` key shown in the dialog. **It is shown once.** The console keeps only a hash. If you lose it, rotate the key (API keys > Rotate) and use the new one.
6. Note the **Project ID**, **Environment ID** (for example `prod`) and the app's **App ID**. They go into `CLOUD_PROJECT`, `CLOUD_ENV` and `CLOUD_APP`.

A public key (`ecp_...`) is refused at startup: it cannot call this API and must never be used here.

## 2. Configure

Settings come only from environment variables. For local use you can copy `.env.example` to `.env` (git-ignored; real environment variables win over it).

| Variable | Meaning |
|---|---|
| `CLOUD_API_BASE` | API address. Default `https://api.almhdy24.com`. https is required, except for `localhost` and `127.0.0.1`. |
| `CLOUD_PROJECT`, `CLOUD_ENV`, `CLOUD_APP` | Project ID, environment ID (default `prod`) and the App ID that owns the key. |
| `CLOUD_SERVER_KEY` | The `ecs_` key. Never sent to a browser, never logged. |
| `ADMIN_USER` | Login name. Default `admin`. |
| `ADMIN_PASSWORD_HASH` | `scrypt$N$r$p$saltB64$hashB64`. Make it with `node scripts/hash-password.js`. |
| `SESSION_SECRET` | 32 random bytes as hex. Make it with `node scripts/gen-secret.js`. |
| `COOKIE_SECURE` | `1` sends the session cookie only over HTTPS. Default `1` when `NODE_ENV=production`, else `0`. |
| `SESSION_HOURS` | Session length. Default `8`. |
| `HOST`, `PORT` | Listen address. Default `127.0.0.1:3000`. |
| `TRUST_PROXY` | `1` behind your own reverse proxy: uses `X-Forwarded-For` (last entry) for rate limits and `X-Forwarded-Host` for the origin check. Default `0`. |
| `TZ_NAME`, `TZ_LABEL` | Display time zone and its label. Defaults `Africa/Khartoum` and `GMT+2 Khartoum`. |
| `ENV_FILE` | Path of an env file other than `./.env`. |

Make the password hash and the session secret (the password is read from the terminal or stdin, never from the command line):

```sh
node scripts/hash-password.js        # prompts twice, prints the ADMIN_PASSWORD_HASH value
node scripts/gen-secret.js           # prints the SESSION_SECRET value
```

Startup fails at once, with a list of what is wrong, when a required value is missing, the key is not an `ecs_` key, the hash is malformed or the secret is too short.

## 3. Run locally

```sh
cd license-admin
cp .env.example .env     # fill it in
node server.js           # or: npm start
```

Open `http://127.0.0.1:3000`. Local HTTP works with `COOKIE_SECURE=0`. `GET /healthz` answers `{"ok":true}` with no upstream call; `/healthz?deep=1` (signed in) also calls the API. `SIGTERM` shuts down gracefully. A restart signs everyone out.

## 4. Deploy on Plesk (Node.js extension)

1. Create a subdomain such as `licenses.example.com` and issue a Let's Encrypt certificate. Turn on "Permanent SEO-safe 301 redirect from HTTP to HTTPS".
2. Upload the `license-admin/` folder (without `.env`) to the subscription, for example `/license-admin`.
3. **Node.js** for that domain: *Node.js version* 20 or newer, *Application mode* `production`, *Application root* `/license-admin`, *Document root* the folder that contains `public` (it is not served directly; the app serves its own `public/`), *Application startup file* `server.js`.
4. **Custom environment variables:** add the variables from section 2 in the Plesk screen. Set `TRUST_PROXY=1` and `COOKIE_SECURE=1`. Do not set `HOST` or `PORT`: Plesk (Passenger) provides the port.
5. Press **Restart App**. Open `https://licenses.example.com/healthz`.

Passenger starts `server.js` and supplies the port itself. If your Plesk setup instead needs an explicit reverse proxy (or you run it under systemd or PM2), use one of these.

nginx:

```nginx
server {
  listen 443 ssl http2;
  server_name licenses.example.com;
  # ssl_certificate ...; ssl_certificate_key ...;
  location / {
    proxy_pass http://127.0.0.1:3000;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $remote_addr;      # replaces any client-sent value
    proxy_set_header X-Forwarded-Host $host;
    proxy_set_header X-Forwarded-Proto https;
    # allow 203.0.113.7; deny all;                       # optional IP allow-list
  }
}
```

Apache:

```apache
<VirtualHost *:443>
  ServerName licenses.example.com
  ProxyPreserveHost On
  RequestHeader set X-Forwarded-Proto "https"
  ProxyPass / http://127.0.0.1:3000/
  ProxyPassReverse / http://127.0.0.1:3000/
  # Require ip 203.0.113.7
</VirtualHost>
```

With `TRUST_PROXY=1` the proxy must set `X-Forwarded-For` itself (the examples overwrite it). Never expose the app's own port to the internet in that mode.

## 5. Key rotation

1. Console: **API keys > Rotate** on the server key (the old key stops at once). Copy the new `ecs_` key.
2. Update `CLOUD_SERVER_KEY` (Plesk environment variables or `.env`) and restart the app (everyone signs in again).
3. Check `/healthz?deep=1` while signed in. Rotate the same way if the key may have leaked, and also rotate `SESSION_SECRET` (restart).

## 6. Security notes

- The key is read once at startup, is sent only to `CLOUD_API_BASE` in the `X-Project-Key` header, and never appears in a page, header, log line or error. Logs pass through a scrubber as a second guard.
- Login: scrypt password check with constant-time comparison (both user and password are always checked), in-memory limiter per address and global with doubling delays (3 free failures, then 5 s, 10 s, 20 s ... up to 15 min; a global limit after 15 failures from any address). The owner can be locked out while someone is attacking: wait it out or restart the app.
- Session cookie `la_session`: signed (HMAC-SHA256), `HttpOnly`, `SameSite=Strict`, `Secure` when enabled, expires after `SESSION_HOURS`, new id on every login, ended by Sign out or **Sign out everywhere** (bumps a server-side epoch).
- Every POST needs a CSRF token tied to the session and a same-origin `Origin`/`Sec-Fetch-Site`. Bodies are limited to 16 KiB and must be `application/x-www-form-urlencoded`.
- Strict CSP (`default-src 'self'`, no inline script or style), `nosniff`, `no-referrer`, `frame-ancestors 'none'`, HSTS when secure, `no-store` on pages. All output is HTML-escaped; user text is rendered with `dir="auto"`.
- Every change sends a fresh `Idempotency-Key` created when the form is drawn, so a double submit is replayed by the API and never duplicated. The API stores the answer of `issue` and `invite` for 24 hours, so repeating the same submit shows the same one-time code.
- The one-time `lic_` code is rendered only in the response that issues it. This app stores it nowhere and writes it to no log.
- Audit: one JSON line per admin action on stdout (`type`, `action`, `user`, `ip`, `ok`, license id, API code). No labels, no codes, no key.
- Suggested hardening: restrict the domain to your own IP address at the proxy, keep the app on `127.0.0.1`, use a long password, keep `.env` unreadable by others (`chmod 600`).
- Not covered: this app has one account and no multi-user roles by design.

## 7. Behaviour notes

- Overview counts come from the newest 100 licenses (one `list` call); a `+` means more exist. Recent events are gathered from the five newest licenses.
- The API has no total count, so lists show the range and "more available".
- `trials` lists the trials of the app in `CLOUD_APP` only.
- Times are shown in `TZ_NAME` with the label, a relative text, and the ISO time in the tooltip.

## 8. Troubleshooting

| Code (HTTP) | Meaning and fix |
|---|---|
| `denied` (403) | Key revoked or rotated, wrong app, or the key or the app lacks `licenses.manage`. Redo section 1, steps 3 and 4. |
| `disabled` (403) | Licenses are off, the app is disabled, or the environment is paused. Section 1, step 1. |
| `unknown_app` (404) | `CLOUD_APP` is wrong or the app is suspended. |
| `not_found` (404) | Wrong `CLOUD_API_BASE`, `CLOUD_PROJECT` or `CLOUD_ENV`. |
| `project_trashed` (410) | The environment is in Trash. Restore it in the console. |
| `auth_required` (403) | Authentication is off, so user search and account licenses are unavailable. |
| `idempotency_mismatch` (409) | The same form was sent with different data. Reload the page. |
| `too_many` (429) | API limit: 120 reads and 30 changes per minute per address, 240 and 60 per key. Wait for `Retry-After`. |
| `upstream_timeout` (-) | No answer in 15 s. A change may have been saved: check the license before repeating. |
| `upstream_unreachable`, `upstream_redirect`, `invalid_response` (-) | Network, address or proxy problem between this app and the API. |
| `unavailable` (503) | API trouble. Try again. |
| Startup message about `ecp_` | You used a public key. Create a **Server (secret)** key. |
| Login always fails | Regenerate `ADMIN_PASSWORD_HASH` with the script; check `ADMIN_USER`. After repeated failures wait for the lockout to end. |
| Redirected to sign in again | Session expired, the app restarted, or "Sign out everywhere" was used. |

## 9. Tests

```sh
npm test                    # node --test test/*.test.js, against a fake API that follows docs/API.md
npm run check               # node --check on every JavaScript file
```

`test/live-check.js` is not run by default. It calls the real admin API with the key from the environment (read-only, plus a throwaway license with `LIVE_WRITE=1`) and never prints the key or a code:

```sh
CLOUD_PROJECT=my-project CLOUD_APP=my-app CLOUD_SERVER_KEY=ecs_... node test/live-check.js
LIVE_WRITE=1 CLOUD_PROJECT=... node test/live-check.js
```

## How this was verified

Source reading, not a running console: Licenses service and its opt-in in `panel.almhdy24.com/src/pages/Settings.vue` and `Projects.php` (`licenses` in the services list); scope editing in `pages/Apps.vue` (the edit dialog lists `allowed_scopes`, which includes `licenses.manage` from `Projects::SCOPES`) while `components/AddAppWizard.vue` filters `SERVER_ONLY_SCOPES`; key creation in `pages/Keys.vue` (server keys offer only the scopes the app holds, minus public-only scopes) and `Projects.php` (`invalid_scope` unless the app holds the scope, server keys cannot hold public scopes, `licenses.manage` cannot be on a public key); admin route and scope in `Gateway.php` (`licenseAdmin`, `admin-*` maps to `licenses.manage`, server key only, no `Origin`).
