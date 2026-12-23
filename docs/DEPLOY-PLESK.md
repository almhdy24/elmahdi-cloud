# Deploying Elmahdi Cloud on Plesk

Build with `php tools/make-plesk-release` (about two minutes). Output goes to `release/plesk/` (gitignored):

| File | What |
|---|---|
| `api.almhdy24.com-plesk.zip` | the API, ready to extract |
| `panel.almhdy24.com-plesk.zip` | the console, static files |
| `control-mysql.sql` | the console database schema, ready to import into MySQL/MariaDB |
| `SHA256SUMS` | checksums of both zips and the SQL file |
| `PRIVATE-credentials.txt` | owner password, TOTP secret, otpauth URI (mode 600, never uploaded) |

Every build generates **new** secrets and a **new** owner password. Always deploy the two zips and the credentials file from the same run. The API zip holds no database: the console state (projects, keys, apps, sessions, audit, usage) lives in MySQL, and each environment's own data (documents, users, files) stays in SQLite files under `writable/cloud/`. The zip contains only a fresh `owner.php` (password hash, TOTP secret, signing key).

## Layout

```
/home/almhdy24.com/api.almhdy24.com/      <- extract the API zip here (OUTSIDE any web root)
    .env            600   production settings and fresh keys
    .htaccess       644   fallback only (see "If the document root cannot be changed")
    app/ system/ vendor/    755/644, code only
    writable/       750/640   cloud/owner.php, one SQLite file per environment (created later), logs, cache
    public/         755/644   <- the domain's document root: index.php, .htaccess, robots.txt, .user.ini
/home/almhdy24.com/panel.almhdy24.com/    <- extract the panel zip here; it is the document root
```

The API domain's document root must be `.../api.almhdy24.com/public`. The path `/home/almhdy24.com/api.almhdy24.com` is also written into `public/.user.ini` (`error_log`); if you use another folder, edit that one line.

## Checklist

### 1. Domains and DNS

1. Websites & Domains > Add Subdomain (or Add Domain) for `api.almhdy24.com` and `panel.almhdy24.com`. DNS A records point at the server.
2. Panel and API must stay on the same registrable domain (`almhdy24.com`). The session cookie is `__Host-ec`, `Secure`, `HttpOnly`, `SameSite=Strict`; the browser sends it from the panel origin to the API because both are same-site.

### 2. PHP (both subdomains)

1. Websites & Domains > the domain > PHP Settings: PHP **8.5.x**, handler **FPM application served by Apache**.
2. Extensions the code needs (found by reading it; `Health.php` checks the first six):

| Extension | Used for |
|---|---|
| `pdo_mysql` | the console database (MySQL/MariaDB) |
| `pdo_sqlite`, `sqlite3` | per-environment data (documents, users, files) |
| `openssl` | provider secret vault (`openssl_encrypt`) |
| `curl` | R2, Resend, OpenAI and Gemini calls (R2 needs curl with SigV4, standard in current builds) |
| `mbstring` | text limits |
| `fileinfo` | upload type checks |
| `intl` | CodeIgniter 4 requirement |
| `json`, `ctype`, `hash`, `zlib` | core, normally always on |

In Plesk they appear as toggles under Tools & Settings > PHP Settings > (version) > Extensions (administrator) or in the domain's PHP Settings. If a toggle is missing, ask the host. After login, Overview > Health shows which extension is missing.

3. PHP settings (domain PHP Settings): `display_errors` **Off**, `log_errors` On. `public/.user.ini` already sets `display_errors=0`, `display_startup_errors=0`, `log_errors=1` and `error_log` inside `writable/logs`. Keep `memory_limit` at the host's 128M and `max_execution_time` at 30: the code is written for those limits (backups and disk measurement are chunked). `post_max_size` 50M is fine (the API caps bodies itself).
4. Note `open_basedir` is the web space: everything the API reads or writes is inside it.

### 2b. The console database (MySQL / MariaDB)

Needs MySQL 8.0.13+ or MariaDB 10.4+ (Plesk's default MariaDB is fine).

1. Websites & Domains > `api.almhdy24.com` > Databases > Add Database. Use exactly the **database name, user and password** printed in `PRIVATE-credentials.txt` under "MySQL" (name and user are `ec_console`; the password is random and is also in the API's `.env`). Related site: `api.almhdy24.com`. Character set utf8mb4 if asked.
2. Databases > the new database > phpMyAdmin > select the database > Import > choose `control-mysql.sql` > Go. It creates 41 tables and two seed rows. It never drops or deletes anything, so importing it again later is safe.
3. If your host adds a prefix to names (for example `almhdy_ec_console`), edit `database.default.database` and `database.default.username` in the API's `.env` to match. Keep host `localhost`.
3b. **Trash columns (existing databases only).** A database imported before the Trash feature has no `trashed_at`, `purge_after` and `purge_started` columns, and `CREATE TABLE IF NOT EXISTS` cannot add them, so importing the new `control-mysql.sql` again is not enough. Run this once in phpMyAdmin (SQL tab, with the console database selected):

   ```sql
   ALTER TABLE projects
     ADD COLUMN trashed_at BIGINT NULL,
     ADD COLUMN purge_after BIGINT NULL,
     ADD COLUMN purge_started BIGINT NULL;
   ```

   On MariaDB you can write `ADD COLUMN IF NOT EXISTS` for each column to make it repeatable; on MySQL, running it twice fails with "Duplicate column name", which is harmless. A new database imported from the current file already has the columns. Until the ALTER is applied, everything else works and the console answers `schema_outdated` (Project settings, Trash shows the same hint) when you try to use Trash. SQLite (local preview) adds the columns by itself on the first owner request. See `docs/TRASH.md`.
4. Console data is **not** inside the console's own Backups (those copy each environment's SQLite file). Back the MySQL database up with Plesk's backup or an export from phpMyAdmin (Export > Quick > SQL) before upgrades.

### 3. SSL and HTTPS

1. For each subdomain: SSL/TLS Certificates > Let's Encrypt (tick "Secure the domain", not wildcard).
2. Hosting Settings > "Permanent SEO-safe 301 redirect from HTTP to HTTPS" on. HSTS is also sent by both packages.

### 4. Upload and extract

1. File Manager (Websites & Domains > Files). Upload `api.almhdy24.com-plesk.zip` to `/home/almhdy24.com/` and `panel.almhdy24.com-plesk.zip` into `/home/almhdy24.com/panel.almhdy24.com/`.
2. Create the folder `api.almhdy24.com` next to your other site folders (if the subdomain wizard already created one, empty it first).
3. Select the API zip > Extract Files > target `/home/almhdy24.com/api.almhdy24.com/`. Panel zip > Extract Files > its own folder.
4. Check that `.env` and `public/.user.ini` are visible (tick "Show hidden files").
5. **Delete both zips** from the server.

### 5. Document roots

1. `api.almhdy24.com` > Hosting Settings > Document root: `api.almhdy24.com/public`. Apply.
2. `panel.almhdy24.com` > Hosting Settings > Document root: `panel.almhdy24.com` (the folder that holds `index.html`).

#### If the document root cannot be changed

Leave it at the API folder itself. The root `.htaccess` then denies `app/`, `system/`, `vendor/`, `writable/`, dotfiles and data extensions and routes everything else into `public/`. This is a fallback: moving the root is safer, because it does not depend on `.htaccess` being honoured.

### 6. Permissions

Plesk's extractor may ignore the modes stored in the zip. Required: directories 755, files 644, `writable/` directories 750 and files 640, `.env` 600, no executable bits.

**File Manager clicks**: select the API folder > Change Permissions (the lock icon) for each item: `.env` = owner read and write only (600); `writable` = owner full, group read and execute, others nothing (750), tick "Apply to subdirectories" is **not** available for files separately, so use the Scheduled Task below for the whole tree.

**Scheduled Task (recommended)**: Tools & Settings > Scheduled Tasks (or the domain's Scheduled Tasks) > Add Task > Run a command > Run now, then delete the task:

```sh
cd /home/almhdy24.com/api.almhdy24.com && find . -type d -exec chmod 755 {} + && find . -type f -exec chmod 644 {} + && find writable -type d -exec chmod 750 {} + && find writable -type f -exec chmod 640 {} + && chmod 600 .env
```

Run the same one-liner after every upgrade. For the panel folder: `cd /home/almhdy24.com/panel.almhdy24.com && find . -type d -exec chmod 755 {} + && find . -type f -exec chmod 644 {} +`.

### 7. Panel: static files, headers and caching

By default Plesk serves static files (js, css, woff2, txt, html...) straight from nginx and Apache never sees them, so the `.htaccess` headers (CSP, HSTS, cache rules) would **not** apply. Use one of the two fixes.

**(a) Turn off smart static processing.** panel.almhdy24.com > Apache & nginx Settings > untick "Smart static files processing" (and "Serve static files directly by nginx" if shown) > OK. Every request then reaches Apache and `.htaccess` works as written.

**(b) Keep nginx static and paste the same rules.** panel.almhdy24.com > Apache & nginx Settings > "Additional nginx directives":

```nginx
# Elmahdi Cloud panel: same headers and cache rules as the shipped .htaccess.
add_header Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self' https://api.almhdy24.com; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'" always;
add_header Strict-Transport-Security "max-age=31536000" always;
add_header X-Content-Type-Options "nosniff" always;
add_header X-Frame-Options "DENY" always;
add_header Referrer-Policy "no-referrer" always;
add_header Permissions-Policy "camera=(), microphone=(), geolocation=()" always;
add_header X-Robots-Tag "noindex, nofollow" always;
autoindex off;
error_page 404 /404.html;

location ~ /\. { return 404; }
location ~* \.map$ { return 404; }

# add_header in a location replaces the inherited ones, so the headers are repeated.
location ^~ /assets/ {
    add_header Cache-Control "public, max-age=31536000, immutable" always;
    add_header Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self' https://api.almhdy24.com; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'" always;
    add_header Strict-Transport-Security "max-age=31536000" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Robots-Tag "noindex, nofollow" always;
}
location = /index.html {
    add_header Cache-Control "no-cache" always;
    add_header Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self' https://api.almhdy24.com; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'" always;
    add_header Strict-Transport-Security "max-age=31536000" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "DENY" always;
    add_header Referrer-Policy "no-referrer" always;
    add_header Permissions-Policy "camera=(), microphone=(), geolocation=()" always;
    add_header X-Robots-Tag "noindex, nofollow" always;
}
```

Also in the API domain's "Additional nginx directives" (defence in depth, nothing there is public anyway):

```nginx
location ~ /\.(?!well-known) { return 404; }
location ~* \.(sqlite|sqlite-wal|sqlite-shm|backup|log|sql|bak)$ { return 404; }
```

**Generic Apache 2.4 vhost (non-Plesk)**

```apache
<VirtualHost *:443>
    ServerName panel.almhdy24.com
    DocumentRoot /var/www/panel.almhdy24.com
    SSLEngine on
    # SSLCertificateFile / SSLCertificateKeyFile ...
    <Directory /var/www/panel.almhdy24.com>
        AllowOverride All        # the shipped .htaccess carries every rule
        Require all granted
    </Directory>
    # needs: mod_headers mod_mime (mod_deflate or mod_brotli optional)
</VirtualHost>

<VirtualHost *:443>
    ServerName api.almhdy24.com
    DocumentRoot /srv/api.almhdy24.com/public     # app/ system/ vendor/ writable/ .env live one level up
    SSLEngine on
    <Directory /srv/api.almhdy24.com/public>
        AllowOverride All
        Require all granted
    </Directory>
    # needs: mod_rewrite mod_headers, PHP 8.5 via php-fpm (proxy_fcgi) or mod_php
</VirtualHost>
```

The router is hash-based (`#/overview`), so no rewrite rules are needed for the panel. All build assets are referenced as `/assets/...` from the domain root, which is why the panel must be served from the root of `panel.almhdy24.com`, not from a sub-folder.

### 8. First requests

From any computer:

```sh
curl -sI https://api.almhdy24.com/ | head -20      # 200, Strict-Transport-Security, X-Content-Type-Options, no X-Powered-By
curl -s  https://api.almhdy24.com/                 # {"service":"Elmahdi Cloud","version":"2","status":"online"}
curl -sI https://panel.almhdy24.com/ | head -20    # 200, content-security-policy, strict-transport-security, cache-control: no-cache
curl -sI https://panel.almhdy24.com/assets/$(curl -s https://panel.almhdy24.com/ | grep -o 'index-[A-Za-z0-9_-]*\.js' | head -1) | grep -i "cache-control\|content-type"
```

Expected on the asset: `cache-control: public, max-age=31536000, immutable` and a JavaScript content type.

Files that must not be served (each prints 403 or 404):

```sh
for u in https://api.almhdy24.com/.env https://api.almhdy24.com/.user.ini https://api.almhdy24.com/writable/ \
         https://api.almhdy24.com/writable/cloud/control.sqlite https://api.almhdy24.com/app/Config/App.php https://api.almhdy24.com/system/Boot.php \
         https://api.almhdy24.com/vendor/autoload.php https://panel.almhdy24.com/.htaccess https://panel.almhdy24.com/assets/index.js.map; do
  printf '%s  ' "$u"; curl -s -o /dev/null -w '%{http_code}\n' "$u"
done
```

CORS: the panel origin is allowed, any other is refused:

```sh
curl -si -X OPTIONS https://api.almhdy24.com/api/v1/owner/login -H 'Origin: https://panel.almhdy24.com' -H 'Access-Control-Request-Method: POST' | grep -i "^HTTP\|access-control"   # 204, allow-origin exactly https://panel.almhdy24.com, allow-credentials true
curl -si -X OPTIONS https://api.almhdy24.com/api/v1/owner/login -H 'Origin: https://evil.example' -H 'Access-Control-Request-Method: POST' | grep -i "^HTTP\|access-control"        # 403 and no access-control header
curl -s  -X POST https://api.almhdy24.com/api/v1/owner/login -H 'Origin: https://evil.example' -H 'X-Cloud-Console: 1' -H 'Content-Type: application/json' -d '{}'                   # {"ok":false,"code":"origin",...}
```

An error must not leak: `curl -s -X POST https://api.almhdy24.com/api/v1/owner/login -H 'Origin: https://panel.almhdy24.com' -H 'X-Cloud-Console: 1' -H 'Content-Type: application/json' -d '{bad'` returns a short JSON error with no path or stack trace.

### 9. Log in

1. Open `https://panel.almhdy24.com/`.
2. Add the authenticator entry: scan or paste the `otpauth://` URI from `PRIVATE-credentials.txt` (Google Authenticator, Aegis, 1Password...), or enter the TOTP secret manually (type: time-based, SHA1, 6 digits, 30 s).
3. Enter the owner password and the current 6-digit code. Tick "Remember this device" only on your own phone.
4. Right after the first login, in this order. **Do not change anything in `.env`.**
   1. Overview > Health: Server should read Healthy; if an extension is missing, fix it in PHP Settings.
   2. Create the first project: choose "Create your first project", name `My App`, ID `my-app`, first environment `prod`.
   3. Activity and backups > Backups > Create backup (an empty one, to prove the path works).
   4. Apps > Register app, then API keys > Create key (public key for the app, secret keys for servers only). Copy the key from the dialog: it is shown once.
   5. Move `PRIVATE-credentials.txt` off the build machine into your password manager.

## Troubleshooting

- **Panel returns 500 and the Apache log says `AH00124 ... 10 internal redirects`**: either the files are not readable by the web server (the extractor ignored the zip modes: run the permissions one-liner from step 6 on the panel folder), or the API zip's root `.htaccess` (the fallback) sits in a folder above the panel and rewrites its requests into `public/`. Extract the API zip into its own folder, never into one that also holds other sites, and delete that root `.htaccess` whenever the API document root is already `.../public`.
- **API `/robots.txt` returns 403**: file permissions, same one-liner on the API folder.

## Defaults for one owner

Fixed in the code, so no `.env` tuning is needed: 12 environments per installation, 16 apps and 64 keys per environment, 100 collections, 500 notices, backups keep the last 3, local files at most 1 MiB, documents at most 12,288 bytes, owner login 10 attempts per minute per IP plus a global 30, signed-in owner 12 hours (30 days with "remember"), TOTP replay protection, `Retry-After` on 429 and 503. Per-app daily request, AI and mail caps are set in Apps. Time is UTC in storage; the console shows GMT+2 (Africa/Khartoum).

Rate limits use `REMOTE_ADDR`. Plesk's Apache runs `mod_remoteip` behind nginx, so that is already the real client address, and forwarded headers are deliberately not trusted (`app.proxyIPs` stays empty) so nobody can spoof their IP. If you ever see all clients limited together, ask the host whether `mod_remoteip` is active.

## Upgrade procedure

Replace `app/`, `system/`, `vendor/` and `public/` only. **Keep `writable/` and `.env`.**

1. Console > Activity and backups > Create backup for every environment (Backups keeps 3 each).
2. File Manager: rename `app` > `app.old`, `system` > `system.old`, `vendor` > `vendor.old`, `public` > `public.old` (this is the rollback copy).
3. Upload the new zip, extract it into a **temporary folder** `release-new/` (not on top of the live folder).
4. Move `app`, `system`, `vendor`, `public` from `release-new/` into the API folder. Do **not** move `writable/`, `.env` or `.htaccess` (the live ones stay).
5. Run the permissions one-liner from step 6. Delete `release-new/` and the zip.
6. If the release notes mention a schema change, import the new `control-mysql.sql` again (safe: it only creates what is missing). A change to an existing table (the Trash columns, step 2b.3b) needs the `ALTER TABLE` shown there. Then open the console, Overview > Health, and test one login. Push notifications (`docs/PUSH.md`) need the schema above (four `push_*` tables) and outbound HTTPS from PHP to `oauth2.googleapis.com` and `fcm.googleapis.com`.

New builds contain a different `.env` and `owner.php`: ignore them. Your live `.env` and `writable/cloud/owner.php` keep working. (If a new version needs a new `.env` key, the release notes in `docs/HANDOFF.md` say so.)

**Rollback**: delete the new `app system vendor public`, rename the `.old` folders back, rerun the permissions one-liner. Data is untouched because `writable/` was never replaced. If data was damaged, console > Activity and backups > Restore (needs the environment paused, owner password and the backup digest) or copy back a `.backup` file from `writable/cloud/` (backups live next to each environment database).

## Do not

- Do not expose `app/`, `system/`, `vendor/`, `writable/` or `.env` through the web. The document root is `.../public`.
- Do not leave a zip on the server. Delete it after extracting.
- Do not reuse dev keys, the dev owner password or anything from `private/`. This build has its own.
- Do not overwrite `writable/` or `.env` when upgrading.
- Do not commit `release/` or `PRIVATE-credentials.txt`.
- Do not run `tools/init.php` on the server (it is a local SQLite tool). Do not drop tables or empty the MySQL database: that is every project, key and session.

## Verification

Run by `tools/verify-plesk-release` at the end of every build (the build fails if any check fails). Last full run on branch `release/plesk`, build machine Termux, PHP 8.5.12: **144 checks, 0 failures**.

| Check | Method A | Method B (independent) |
|---|---|---|
| Archives sound | `unzip -tq` on both zips | Python `zipfile.testzip()` |
| Checksums | `sha256sum -c SHA256SUMS` | recomputed with `hashlib` and compared with the file |
| PHP syntax | `php -l` on all 766 PHP files of the staged tree (builder) | the smoke test boots the same files under `php -S` |
| Modes in the API zip (979 entries) | `zipinfo -l` permission strings | `zipfile` `external_attr` bits |
| Contents | allow-list: top level is exactly `app system vendor writable public .env .htaccess`; no tests, docs, `*.md`, maps, logs, backups, `.git`, `node_modules`, `private`, demo data; the only sqlite file is the empty `writable/cloud/control.sqlite` | the builder copies only app, system and runtime vendor packages (4: escaper, constant_time_encoding, google2fa, psr/log) |
| Panel zip | equals a fresh `dist/` byte for byte (35 files) | extra static files equal `panel.almhdy24.com/static/` |
| Secrets | the generated password, TOTP secret, signing key and encryption key appear only in their own files (`.env`, `owner.php`); the plain password appears nowhere; no private keys or provider tokens in either zip | pattern scan for PEM keys, `ecs_`, AWS, Resend, OpenAI, Google keys |
| Console database | a throwaway MariaDB is created with the database, user and password from the shipped `.env`, `control-mysql.sql` is imported twice (second run proves it is re-runnable), 36 tables | row counts read back with the `mariadb` client: project, audit and session rows and the TOTP step are in MySQL |
| Login and owner actions | `curl`: wrong password 403, login with the build password plus a generated TOTP code 200, sessions, health, create project, view | `urllib`: health with the session cookie, no session means no data |
| CORS | `curl`: panel origin gets 204 with exactly that origin and credentials; another origin 403 with no CORS header; no Origin 403 | `urllib`: same two results |
| Leaks | invalid JSON, unknown action, missing project, unknown route and an oversized body return JSON errors with no stack trace, path, SQL or `X-Powered-By` | `urllib`: `Cache-Control: no-store`, `nosniff`, no `X-Powered-By` |
| Not served | `/.env`, `/.user.ini`, `/writable/cloud/control.sqlite`, `/app/...`, `/system/...` return 404 | response body contains no env or database text |
| Files created at run time | no file under `writable/` is world-accessible after the smoke test; no traceback in the PHP log | |

Smoke test conditions: the zip was extracted to a temporary directory, `.env` there was edited only for plain http and `127.0.0.1` (`app.baseURL`, `forceGlobalSecureRequests=false`; the shipped file was not touched), `php -S` on a free port with `public/` as the document root, only that pid was stopped and the directory deleted.

### Not verified here (do on the server)

- No Apache or Plesk exists on the build machine, so `.htaccess` files, Plesk's nginx behaviour and `mod_remoteip` were **not executed**. The nginx block in step 7(b) **was** tested: `nginx -t` passes for both blocks, and a temporary nginx on a free port served the unzipped panel with that block (`/` and `/assets/*.js` returned the CSP, HSTS and nosniff headers, `no-cache` for the page and `public, max-age=31536000, immutable` for the hashed asset; `/.htaccess`, `*.map` and unknown paths returned 404). It was stopped afterwards. The Apache rules are standard directives but untested.
- No browser: the CSP (`style-src 'self'`) was checked by reading the build output (no inline script, style attribute or handler in `index.html`; the 404 page uses `/404.css`). Open the console once with DevTools and confirm no CSP violation in the console.
- TLS, HSTS and cookies with the `Secure` flag cannot be exercised over plain http; the smoke test checked the `Set-Cookie` flags only.

## Decisions made while building

- The API needs `writable/cloud/owner.php` to answer at all (`not_initialized` otherwise), so the zip ships that file and nothing else under `writable/` besides empty skeleton folders. The console database is MySQL, created from `control-mysql.sql` before first use (without it the API answers `store_missing`).
- The console database moved to MySQL; per-environment data did not. `MysqlStore` maps the SQLite dialect the console code uses (`INSERT OR IGNORE`, `ON CONFLICT`, `rowid` sub-selects, `GLOB`, reserved words) so one code base serves both. SQLite stays the default when no `database.default.*` is set (local preview and tests).
- There is no "delete project" action in the API, so the smoke test creates a throwaway project, pauses it and removes the whole temporary directory.
- Owner credentials live in `owner.php`, not in `.env`: that is the only place the code reads them. `.env` carries framework settings and a fresh `encryption.key` (not used by the app code today, kept because CodeIgniter expects one).
- The CORS origin is fixed in `Gateway.php` (`https://panel.almhdy24.com`), not read from `.env`. No PHP was changed for this release.
- `system/` is the framework's `system` directory moved out of `vendor/`; the Composer class maps were rewritten to match (846 path replacements, checked by the smoke test booting the whole framework).


## Release packages: upgrade zip versus first-install secrets (audit F-18)

`tools/make-plesk-release` no longer puts `.env` or `writable/cloud/owner.php` into any zip. After the full package is built and verified, `tools/split-plesk-release.py` writes `api.almhdy24.com-upgrade.zip` (app, system, vendor, public only: it never touches `writable/`, `.env` or `.htaccess`) and moves the two secrets to loose private files in `release/plesk/first-install/` (mode 600). `tools/zip-guard.py` then fails the build if any zip holds `owner.php`, `.env*`, `private/`, data under `writable/`, SQLite, backup, log, key or service-account files. Use the loose files only for the very first install; never copy them onto a running site. Run `python3 tools/zip-guard.py <zip>` on any zip before you upload it. Test: `python3 test/zip-guard.py`.
