# Elmahdi Cloud

A single-owner console built with Vue 3, TypeScript and Vite. The API runs on CodeIgniter 4 with SQLite data stores (the console database is MySQL in production). Every environment has its own settings, keys, accounts and resources.

Hosting: HelioHost, managed through its Plesk control panel. Production is live: the Waraqatak apps (1.6.2) use the API. Changes to public routes, fields and error codes are additive only (see `AGENTS.md`).

## Running locally

- Open the [owner console](http://127.0.0.1:8787/), the [API status](http://127.0.0.1:8788/api/v1/health) and the [PHP app](http://127.0.0.1:8790/) on the same device. Use 127.0.0.1.
- Run `php ~/projects/elmahdi-fresh/tools/local.php` in Termux to show the local sign-in details and the current TOTP code. Do not share its output.
- A fresh clone has no `api.almhdy24.com/writable/` (it is git-ignored): `php tools/init.php ...` creates it, and running it again creates it even when the environment already exists.
- For a new installation only, run `php tools/init.php local example Example`, then `php tools/demo.php`, from the elmahdi-fresh folder. The installer refuses to overwrite an existing environment. A separate test environment can be created with `php tools/init.php test sandbox Sandbox`.
- To build, run `npm ci` and then `npm run build` inside panel.almhdy24.com. After stopping any local servers on the same ports, run `sh tools/serve.sh` from the project root. It serves the dist folder only.
- To try Remote Config, choose playground / dev and change show_files. Save the draft, publish it, then reload the app. Try registering an account, editing a document and uploading a small file. The demo app is linked to an App named demo.

## Setting up a new project

1. Choose Add project from the menu and enter the name, Project ID and environment. Repeat the ID with dev or prod to create a separate environment.
2. In Settings, turn on only the services you need. Open Apps and register an App. Enter the package name for Android, the bundle ID for iOS, or a client ID and an HTTPS web origin for Web.
3. An App's accounts and data are private by default. At registration you can share accounts only, or accounts and data, inside the environment. These choices are permanent. Local storage is also bounded by the database limit. Choose the default storage from the allowed backends and set read and write scopes for each.
4. Copy the public key when it is issued. In API keys, issue more limited keys, label them (for example Testing or Official) or revoke them. Rotating a key stops the old one at once. Never put a server key in a web or phone client.
5. See the [services guide](SERVICES.md), [licensing](LICENSING.md) and the [SDK](sdk/dart/README.md).

Client routes without an App are retired. Project keys that are not bound to an App are refused. Older records stay in their databases and are not deleted. Changing sharing settings does not move existing files.

## Preparing a release

1. Keep an encrypted off-server copy of the private files and the database, taken with writes stopped. Test an isolated copy before switching roots. Run `python3 tools/package.py` after building the console, then `cd release && sha256sum -c SHA256SUMS`.
2. Extract api.almhdy24.com.zip into its own folder and point the document root at `public` only. It needs PHP 8.3+ with intl, mbstring, fileinfo, openssl, PDO SQLite and SQLite 3.27+ with JSON (and pdo_mysql for a MySQL console database). cURL is needed for outbound calls and SigV4 for R2. Check that the host allows the connections, the timeouts and the disk quota.
3. For the first installation only, prepare the owner's private data with `php tools/init.php production example Example` if it does not exist yet. Move the contents of private/production/cloud to writable/cloud over a secure channel and never replace an existing database. Give the cloud folder mode 0700 and its files 0600. Keep sign-in details outside the web root. Do not upload private, test or development tools.
4. Run `php preflight.php` from the private API root (without SSH, as a one-off Plesk Scheduled Task: see `docs/SYNC_RELAY.md`). Every line must be PASS. Make sure writable, app and vendor cannot be reached from the web. Test HTTPS, CORS, the SQLite files and file locking on the host itself.
5. Extract panel.almhdy24.com.zip directly into the console's own web root. index.html, assets and .htaccess must be at the root. Node.js is not needed on the host. The source folder cannot be deployed.
6. Check the API status, then sign in and try an App kept for testing before real use. To roll back, restore matching files and data together. Review access, licenses and keys after any full restore.

The packages contain no owner or customer data and no provider secrets. Local tests do not prove the real HelioHost settings or external mail delivery.

## Branches

The repository is on GitHub (`almhdy24/elmahdi-cloud`; public since 23 Dec 2026, the owner's decision). `main` is the reviewed baseline and includes `feat/sync-relay` (sync relay rc.2) and `fix/review-2026-12-23` (docs/AUDIT/REVIEW-2026-12-23.md). Branches that are not merged into `main`:

| Branch | Purpose |
|---|---|
| `audit/fixes` | Security audit fixes and findings (`docs/AUDIT/`): app lifecycle, push step-up, backup download, sign-in throttling, release guard. Not reviewed yet: do not merge blindly. |
| `fix/gateway-cors` | Owner CORS handling in the gateway and its smoke test (`docs/CORS_TEST_PLAN.md`); run the plan on a server first. |
| `feat/admin-remove-trials` | Removes the Trials pages from license-admin. |
| `feat/lab` | Local Lab (`lab/`): loopback test bench for apps against the API. |

Branches already merged into `main` were removed locally; their commits stay in `main` and in the archive bundle. See `docs/BRANCHES.md`.
