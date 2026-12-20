# Licensing and trials (English summary)

The Arabic owner guide is `LICENSING.md` in the repo root. This file covers the flows added with the free trial and the admin API.

## Flows

- **Trial.** Owner enables it per app (Licenses, Free trials: days 1 to 90, features). The app calls `startTrial()` once; the server stores the start and expiry. One trial per installation key, hardware fingerprint and account, so reinstalling, clearing data or signing in elsewhere returns the same trial. `trialStatus()` reports `eligible`, `active`, `expired`, `converted` or `disabled` with `remaining_seconds` from server time (clock skew cannot extend it). While active, `check()` and license-guarded services (`require_database`, `require_storage`, `ai`) accept the trial features.
- **Redeem.** Owner (console or admin API) issues a license and gets a one-time `lic_` code (valid 24 hours, single use). The app redeems it with its installation key (and account token for account or combined licenses). A license converts the trial: state `converted`, license features apply.
- **Admin API.** Your own back office calls `licenses/admin/*` with a server key that has `licenses.manage` (see `docs/API.md`). Use it to list, issue, invite, extend, revoke, release seats, read events, find users and reset trials. Every change needs an `Idempotency-Key`. Calls are audited as `license-api:<action>:<key id>`.
- **Reinstall.** A new installation key on the same hardware or account finds the old trial and is linked to it. A redeemed license is tied to the old installation key: release its seat (console or `release`) and issue a new code. To give someone a fresh trial, use Reset (console, or `trial-reset`); the old trial stays in the list as Reset.

## Storage and deployment

Trial tables (`trial_settings`, `trials`, `trial_claims`) live in the control database. SQLite creates them on first use. On MySQL or MariaDB, re-import `api.almhdy24.com/app/Cloud/control-mysql.sql` once after updating: it only uses `CREATE TABLE IF NOT EXISTS`, so it is safe on a live database. Until then trial calls return 503.

## Limits worth knowing

- Trial settings are per app; disabling stops new trials but lets running ones finish.
- Fingerprints and installation keys are client assertions. A determined user with a rooted device can still obtain a new installation key and fingerprint; the account claim is the strongest of the three. For a personal-use platform this is accepted.
- An idempotent replay of `issue` or `invite` returns the same code for 24 hours (the answer is stored in the control database).

## Admin panel

`license-admin/` is a small dependency-free Node.js panel for the admin API (server key with `licenses.manage`, kept on your server). Setup, deployment and key steps: `license-admin/README.md`.
