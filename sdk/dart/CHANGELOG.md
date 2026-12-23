# Changelog

## 2.5.0
- CloudApp can persist resolved config and its ETag through CloudConfigStorage. Set maxStale to allow bounded fallback for transport errors and HTTP 5xx.

## 2.4.1
- `CloudLicenses.redeem`: if the fallback `check()` fails (network, 5xx, unreadable reply), the original `invalid_invite` is kept.

## 2.4.0
- `CloudApp.trackEvents` with `CloudEvent` properties, the app version and the installation key (daily actives, unique installations, retention, funnels). Properties need the API from 23 Dec 2026.
- `CloudLicenses.redeem` is safe to retry: Idempotency-Key from the code and installation, and a license check before reporting `invalid_invite`.

## 2.3.0
- `CloudConfig`: strict reader for the app config file; `fromConfig` constructors on every client.
- `CloudPush` (FCM token, topics, opt-out; no Firebase dependency), `CloudFeedback`, `CloudBackup` (checksums, typed errors).

## 2.2.0
- `CloudApp`: config with ETag cache, forced-update and maintenance status, notices, events, crash reports; automatic retry with backoff.

## 2.1.0
- `CloudAuth` accounts client with automatic refresh and account deletion; `CloudDocuments` with a change feed.

## 2.0.0
- App ID is required in every client; storage clients per backend (`local`, `r2`).

Earlier history is in the Git log.
