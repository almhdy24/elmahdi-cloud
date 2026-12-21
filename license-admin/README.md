# License admin

A small admin panel for the licenses of your own apps, using the license admin API of Elmahdi Cloud (`docs/API.md`). It is its own Node.js app, so the secret server key stays on your server and never reaches a browser. Node 20 or newer, no dependencies, nothing to install.

Pages: Overview, Licenses (filters, paging, detail, devices, events), Issue license (the one-time `lic_` code is shown once with a Copy button), replacement code, Extend, Release device, Cancel code, Revoke (type the label or ID), Users search.

Overview shows active and pending licenses expiring within 14 days, the five latest issues and recent events. Counts and expiry dates cover the newest 100 licenses.

On Licenses, search by partial label or exact license or user ID. Copy label / ID copies both values. Export CSV downloads all pages of the applied filters with UTC dates and no code, user or device fields. A blank expiry means permanent.

After issuing, use **Issue another** or bookmark its link. Only mode, seats and days travel in the query string (0 days means permanent). Opening Issue license directly starts fresh. The preview updates as you edit.

License details and older events group activity by day in the configured time zone. Copy fingerprint appears only for a pinned license when the API returns a valid fingerprint. The current API normally omits it.

On phones, tables stack into labeled cards. The theme follows your device. At 400px, check both themes with long labels, IDs and feature names. Confirm the page fits without sideways scrolling and the copy buttons remain reachable.

## 1. Get the server key (console)

1. **Project settings > Services:** tick **Licenses** (and **Authentication** if you want account licenses and user search), **Save changes**, confirm.
2. **Apps > Add app:** choose platform **Server**. In the scope list the wizard now offers `licenses.manage` for Server apps only: tick it and register the app. (For an existing app: **Edit** on its row, tick `licenses.manage`, enter your password, **Save changes**.)
3. **API keys > Create key:** pick that app, **Key type: Server (secret)**, tick `licenses.manage`, enter your password.
4. Copy the `ecs_...` key. **It is shown once.** Lost it: **Rotate** the key in API keys.
5. Note the Project ID, Environment ID (for example `prod`) and the App ID.

A public `ecp_` key is refused at startup. A key can only hold scopes its app holds, so step 2 comes before step 3.

## 2. Configure

Environment variables only (a local `.env` file is read if present; it is git-ignored. Copy `.env.example`).

| Variable | Meaning |
|---|---|
| `CLOUD_API_BASE` | Default `https://api.almhdy24.com`. https required except localhost. |
| `CLOUD_PROJECT`, `CLOUD_ENV`, `CLOUD_APP` | Project ID, environment (default `prod`), App ID that owns the key. |
| `CLOUD_SERVER_KEY` | The `ecs_` key. Never sent to a browser, never logged. |
| `ADMIN_USER` | Default `admin`. |
| `ADMIN_PASSWORD_HASH` | From `node scripts/hash-password.js` (asks for the password, not on the command line). |
| `SESSION_SECRET` | From `node scripts/gen-secret.js`. |
| `COOKIE_SECURE` | Default `1` when `NODE_ENV=production`, else `0`. Use `1` on HTTPS. |
| `SESSION_HOURS` | Default `8` without Stay signed in. |
| `REMEMBER_DAYS` | Default `30` with Stay signed in. |
| `HOST`, `PORT` | Default `127.0.0.1:3000`. |
| `TRUST_PROXY` | `1` behind your own reverse proxy (uses `X-Forwarded-For/Host`). Default `0`. |
| `TZ_NAME`, `TZ_LABEL` | Default `Africa/Khartoum`, `GMT+2 Khartoum`. |

Startup stops with a clear list when something is missing or wrong.

## 3. Run

```sh
cp .env.example .env     # fill it in
node server.js           # or: npm start
```

Open `http://127.0.0.1:3000` (use `COOKIE_SECURE=0` for plain local HTTP). `GET /healthz` answers `{"ok":true}`; `/healthz?deep=1` (signed in) also calls the API. SIGTERM shuts down cleanly. Remembered sessions survive restarts.

## 4. Deploy on Plesk (Node.js)

1. Create a subdomain (for example `licenses.example.com`), add a certificate, redirect HTTP to HTTPS.
2. Upload the `license-admin/` folder (without `.env`).
3. Node.js for the domain: version 20+, mode `production`, application root = the folder, startup file `server.js`.
4. Add the variables from section 2 in the Plesk screen, plus `TRUST_PROXY=1` and `COOKIE_SECURE=1`. Do not set `HOST`/`PORT`.
5. Restart the app and open `https://licenses.example.com/healthz`.
6. Optional: allow only your own IP at the web server.

Without Passenger, run `node server.js` (systemd or PM2) and proxy to `127.0.0.1:3000`. The proxy must overwrite `X-Forwarded-For`:

```nginx
location / {
  proxy_pass http://127.0.0.1:3000;
  proxy_set_header Host $host;
  proxy_set_header X-Forwarded-For $remote_addr;
  proxy_set_header X-Forwarded-Host $host;
}
```

Apache: `ProxyPreserveHost On`, `ProxyPass / http://127.0.0.1:3000/`, `ProxyPassReverse / http://127.0.0.1:3000/`, `RequestHeader set X-Forwarded-Proto "https"`.

## 5. Key rotation

Console: **API keys > Rotate** the server key, put the new `ecs_` key in `CLOUD_SERVER_KEY`, restart.

## 6. Security

Scrypt login with a per-address and global failure limiter (the owner can be locked out while under attack: wait or restart); signed HttpOnly SameSite=Strict session with expiry, rotation on login and "Sign out everywhere"; CSRF token and same-origin check on every POST; strict CSP with no inline code, `nosniff`, `no-referrer`, HSTS when secure; all output escaped and `dir="auto"`; a fresh `Idempotency-Key` per form so a double submit is replayed, not duplicated; audit lines (JSON on stdout) without codes or keys. The key and one-time codes are never logged or stored by this app. Keep the app on `127.0.0.1` behind HTTPS.

## 7. Troubleshooting

| Code | Fix |
|---|---|
| `denied` 403 | Key revoked, wrong app, or app/key lacks `licenses.manage` (section 1). |
| `disabled` 403 | Licenses off, app disabled or environment paused. |
| `unknown_app` / `not_found` 404 | Check `CLOUD_APP`, `CLOUD_PROJECT`, `CLOUD_ENV`, `CLOUD_API_BASE`. |
| `auth_required` 403 | Turn on Authentication for user search and account licenses. |
| `too_many` 429 | Wait for the retry time. |
| `upstream_timeout` | A change may have been saved: check the license before repeating. |
| `upstream_unreachable`, `invalid_response` | Network or address problem. |

## 8. Tests

`npm test` runs `node --test` against a fake API that follows `docs/API.md`; `npm run check` runs `node --check` on all files. `test/live-check.js` (not run by default) calls the real API with the key from the environment (`LIVE_WRITE=1` also issues and revokes one throwaway license).
