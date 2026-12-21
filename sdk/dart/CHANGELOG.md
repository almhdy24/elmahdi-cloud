# Changelog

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
