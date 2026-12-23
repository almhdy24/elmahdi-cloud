# Elmahdi Cloud licensing and storage for Dart and Flutter

This client uses the hosted HTTPS API by default. It never needs the owner password, an `ecs_` server key or a signing key. A public `ecp_` key needs `licenses.use`. To obtain account sessions, use the project's auth API with `auth.start`. The client accepts an existing short-lived access token.

## Install

This package is private and not published to pub.dev (`publish_to: none`). Use one of:

```yaml
# 1. From the private Git repository (needs a read-only deploy key or token in CI)
dependencies:
  elmahdi_cloud:
    git:
      url: git@github.com:almhdy24/elmahdi-cloud-dart.git
      ref: v2.3.0

# 2. Vendored copy next to your app (how Waraqatak uses it today)
dependencies:
  elmahdi_cloud:
    path: packages/elmahdi_cloud
```

Minimal use (see the sections below for every client):

```dart
import 'package:elmahdi_cloud/elmahdi_cloud.dart';

final config = CloudConfig.fromJson(await rootBundle.loadString('assets/elmahdi-services.json'));
final licenses = CloudLicenses.fromConfig(config, installationKey: installationKey);
final access = await licenses.check();
if (access.allows('pro')) { /* unlock */ }
```

Source of truth: the `sdk/dart` folder of the Elmahdi Cloud repository; this repository is a read-mostly mirror (see `docs/SDK_SYNC.md` there).

## Device or combined access

The example assumes your application already provides OS secure storage. Serialize initial setup and persist the installation key **before** attempting redemption. Keep that key out of logs, backups, analytics and source control. Do not regenerate it on startup or logout. Reinstallation may require releasing a seat.

```dart
import 'package:elmahdi_cloud/elmahdi_cloud.dart';

// Inside your async initialization method
const project = 'example';
const env = 'prod';
const slot = 'ec.installation.$project.$env';
var installation = await secureStorage.read(key: slot);
if (installation == null) {
  installation = newInstallationKey();
  await secureStorage.write(key: slot, value: installation);
}
final licenses = CloudLicenses(
  project: project,
  app: 'mobile',
  environment: env,
  publicKey: publicAppKey,
  installationKey: installation,
  // Only if required and a suitable platform identifier is available
  hardwareFingerprint: identifier == null
      ? null
      : CloudLicenses.fingerprint(project, env, identifier),
);
try {
  // Pass null for a device without sign-in. Use the current access token for combined access.
  final access = invitation == null
      ? await licenses.check(accessToken: token)
      : await licenses.redeem(invitation, accessToken: token, deviceName: 'Phone');
  if (access.allows('pro')) {
    // Show licensed UI. The API must separately check protected actions.
  }
} finally {
  licenses.close();
}
```

For account-only access, omit installationKey and hardwareFingerprint and pass the signed-in user's access token. Direct account grants need only check(). The owner's optional pin is the exact lowercase value returned by fingerprint(). Obtain platform identifiers only where allowed and necessary. A fingerprint is a client assertion and can be spoofed. This SDK does not implement hardware-backed attestation.

Do not log the invitation. On a timeout after redemption, call check() before retrying. Never equate a network failure with a new grant. CloudError exposes status and code for API rejections. Reauthenticate on an expired account session. Respect 429 and 503 responses and avoid polling.

Protected data requests require their own service scopes and the same session and installation headers. See LICENSING.md in the main project. A client-side check alone cannot prevent a modified client from enabling offline features. This release provides online checks only.


## Free trial

A server-enforced trial (owner enables it per app in the console, off by default). One trial per installation key, hardware fingerprint and account, so reinstalling does not restart it. The client never sends time.

```dart
final trial = await licenses.startTrial();      // idempotent: same installation, same trial
if (trial.isActive) { /* unlock trial.features for trial.remainingSeconds */ }
final status = await licenses.trialStatus();    // eligible, active, expired, converted or disabled
```

`startTrial()` needs an `installationKey`; pass `accessToken` when the user is signed in. A redeemed or admin-issued license makes the state `converted`. When the app is named, `check()` also includes the features of an active trial.

## License admin (server side only)

`CloudLicenseAdmin` takes a server key (`ecs_`) with the `licenses.manage` scope. Never ship it in an app. Changes send an `Idempotency-Key` (generated, or pass `idempotencyKey` to retry safely).

```dart
final admin = CloudLicenseAdmin(project: 'my-app', app: 'my-app-api', serverKey: serverKey);
final issued = await admin.issue(label: 'Ahmed', mode: 'device', features: ['pro'], days: 30);
print(issued.code); // lic_... shown once
final page = await admin.list(status: 'active', limit: 50);
await admin.extend(issued.id, 30);
await admin.resetTrial(subject: userId);
admin.close();
```

Methods: `list get events searchUsers trials issue invite extend revoke release cancelCode resetTrial`. Errors are `CloudError` (status, code, details, retryAfter).


## Registered App storage

Version 2 requires the App ID in both clients. For storage use an App public key with the selected scopes and an access token from that App's Authentication realm. When a storage license is enforced, also pass installationKey and hardwareFingerprint as applicable.

```dart
final storage = CloudStorage(
  project: 'example', environment: 'dev', app: 'mobile',
  publicKey: publicAppKey, accessToken: accessToken,
);
try {
  final saved = await storage.upload('hello.txt', utf8.encode('Hello'));
  // Persist saved.id and saved.backend.name together.
  final contents = await storage.download(saved);
  final page = await storage.list(backend: StorageBackend.local);
  // Pass the backend returned by list when following page['next'].
  await storage.delete(saved);
} finally {
  storage.close();
}
```

Import dart:convert for utf8. The gateway resolves an omitted backend using Default Storage at request time. Explicit overrides are checked against Allowed Backends, App permissions and key scopes. There is no automatic retry on another backend. An unavailable backend, disabled permission, expired session or exhausted quota returns an error. Local files and R2 objects have separate IDs, limits and access paths. The API accepts up to 1 MiB per upload.

## Accounts and documents

```dart
import 'package:elmahdi_cloud/elmahdi_cloud_auth.dart';

final auth = CloudAuth(project: 'my-app', environment: 'prod', app: 'mobile', publicKey: 'ecp_...');
await auth.login(email, password);              // or register(); tokens refresh by themselves
final notes = CloudDocuments(auth, 'notes');
final id = await notes.create({'title': 'مرحبا'});
final doc = await notes.get(id);
try {
  await notes.edit(id, doc.revision, {'title': 'جديد'});
} on CloudError catch (e) {
  if (e.isConflict) { /* re-read, merge, retry */ }
}
await auth.deleteAccount(password);              // removes the account, its documents and local files
```

`CloudError.retryable` is true for 429 and 5xx. A refresh token works once; if the server rejects it the session is cleared and the app must sign in again. Test: `dart run test/auth.dart`.


## App client, retries and sync (2.2.0)

`CloudApp` (`elmahdi_cloud_app.dart`) reads config with an ETag cache and the `status` of forced update and maintenance, notices, events, and `reportCrash`. `CloudAuth` retries outages and limits with backoff and jitter (`maxAttempts`, `retryBase`); every document create, edit and delete carries one `Idempotency-Key` for all of its retries. `CloudDocuments.changes(cursor:)` returns the offline sync feed; when `reset` is true, clear the local copy and start from 0.

## Config file (`CloudConfig`, 2.3.0)

The console builds a config file for each app (`elmahdi-services.json` for Android, `ElmahdiCloud-Info.json` for iOS and macOS, `elmahdi-config.json` otherwise) while the public key is on screen. Bundle it as an asset and build the clients from it; format in `docs/CLOUD-CONFIG.md`.

```dart
final config = CloudConfig.fromJson(await rootBundle.loadString('assets/elmahdi-services.json'));
final cloud = CloudApp.fromConfig(config, version: '1.0.0');
final auth = CloudAuth.fromConfig(config, device: 'phone');
final push = CloudPush.fromConfig(config, installationKey: installation);
final feedback = CloudFeedback.fromConfig(config, installationKey: installation);
final backup = CloudBackup.fromConfig(config, auth);
final licenses = CloudLicenses.fromConfig(config, installationKey: installation);
```

Reading is strict: `CloudConfigError` (an `ArgumentError`, with `reason`) for broken JSON, an unknown `version`, a missing or empty field, a server key (`ecs_`), a key that is not `ecp_` plus 64 hex characters, a server-only scope, a wrong platform or an `api_base` that is not https (loopback http is allowed). Unknown extra fields are ignored. `toString()` never prints the key. Test: `dart run test/config.dart`.

## Push notifications (Firebase Cloud Messaging)

`CloudPush` (in `package:elmahdi_cloud/elmahdi_cloud_push.dart`) tells the platform which FCM token belongs to this installation, which topics it follows and whether the user wants push at all. **The SDK has no Firebase dependency**: your app adds `firebase_messaging`, gets the token and passes it in. The owner sends from the console (Notifications, Push); setup of the Firebase service account is in `docs/PUSH.md`.

The app needs the `push.register` scope and the same public key and installation key as `CloudLicenses`. Everything below throws `ArgumentError` for bad input before any request and `CloudError` for server answers (`e.isInvalidToken`, `e.isNotRegistered`, `e.isTopicLimit`, `e.isPushNotAllowed`, `e.retryable`, `e.retryAfter`).

```dart
import 'package:elmahdi_cloud/elmahdi_cloud_push.dart';

final push = CloudPush(project: 'example', app: 'my-app', publicKey: publicKey, installationKey: installation);

// On every start, and whenever Firebase refreshes the token. It is an upsert; the platform keeps at most 3 tokens per installation.
Future<void> sync(String? token) async {
  if (token == null) return;
  await push.register(token, platform: 'android', appVersion: '1.4.0', locale: 'ar-SD',
      accessToken: accessToken /* optional: links the token to the signed-in account */);
}
await sync(await FirebaseMessaging.instance.getToken());
FirebaseMessaging.instance.onTokenRefresh.listen(sync);

await push.subscribe(['news', 'beta-testers']);   // topics are public labels, never personal data; 20 at most
await push.unsubscribe(['beta-testers']);
await push.setEnabled(false);                      // the user turned notifications off: nothing is sent to this installation
await push.unregister();                           // sign-out or account deletion: removes every token and topic
```

When the user signs out, call `register` again without `accessToken` (or `unregister`) so the token is no longer linked to the account. A token is deleted by the server when Firebase reports it as no longer valid; the next `register` brings a healthy device back.

## Feedback and bug reports

`CloudFeedback` (`package:elmahdi_cloud/elmahdi_cloud_feedback.dart`) sends a report to the owner's inbox and reads the owner's public replies. It needs the `feedback.write` scope, the public key and the same installation key as `CloudPush`. Details and limits: `docs/FEEDBACK.md`.

```dart
final feedback = CloudFeedback(project: 'example', app: 'my-app', publicKey: publicKey, installationKey: installation);
final receipt = await feedback.send(
  kind: FeedbackKind.bug,                 // bug, idea, question, other
  message: 'The app closes when I open settings.',   // 4000 UTF-8 bytes at most; sent exactly as written
  contact: 'me@example.com',              // optional; the owner may answer by email
  appVersion: '1.4.0', platform: 'android', locale: 'ar-SD',
  extra: {'screen': 'settings'},          // 10 keys, 500 bytes
  attachments: [FeedbackFile.fromBytes('screen.png', pngBytes)],   // 3 files, 1 MiB each: png, jpeg, webp, txt, pdf
  accessToken: auth.session?.accessToken, // optional: the person can read it from another device
);
final mine = await feedback.mine();       // status (new/open/resolved) and the owner's replies
await feedback.attach(receipt.id, [FeedbackFile.fromBytes('log.txt', logBytes)]);   // up to 3 files in total
```

Bad input throws `ArgumentError` before any request (control characters are refused, never stripped). `CloudError` helpers: `isFeedbackNotAllowed`, `isFeedbackLimit` (10 reports per installation per day), `isMessageTooLong`, `isUnsupportedType`, `isAttachmentLimit`, `retryable`, `retryAfter`. Sending the same text again within 10 minutes returns the same ticket (`receipt.duplicate`), so retrying after a timeout is safe. Do not put secrets in a report.

## App data backups

`CloudBackup` (`package:elmahdi_cloud/elmahdi_cloud_backup.dart`) keeps encrypted blobs of one signed-in user's app data in the cloud: `put`, `list`, `get`, `delete`. Needs the `backup.use` scope and the Authentication service; it uses a signed-in `CloudAuth` and refreshes its token as usual. Details and limits: `docs/APP-BACKUP.md`.

**Encrypt before you upload.** The server stores the bytes as given and never reads them. The SDK computes and verifies a SHA-256 checksum (a download whose bytes do not match throws `BackupIntegrityError`); it does not encrypt.

```dart
final backup = CloudBackup(auth, project: 'example', app: 'my-app');
final saved = await backup.put(encryptedBytes, name: 'settings', label: '1.4.0', expectedVersion: lastVersion);   // up to 5 MiB (the owner may set less)
try {
  final restored = await backup.get(name: 'settings');    // newest version, checksum verified
  use(restored.bytes);
} on CloudError catch (e) {
  if (e.isBackupNotFound) { /* nothing stored yet */ }
}
final all = await backup.list();                           // versions and the app's limits
await backup.delete(name: 'settings', version: 1);         // or every version of the name
```

`expectedVersion` (the version you last read, `0` for none) turns a lost update into `CloudError.isVersionConflict` with `currentVersion`; nothing is written. The server keeps the newest few versions per name (3 by default). Other typed errors: `isBackupTooLarge`, `isBackupQuota`, `isBackupDisabled`, `isBackupChecksum`, `isBackupNotAllowed`. A failed `put` never damages the previous version; retry a timeout with the same `idempotencyKey`. Deleting the account removes the backups.

## Events with properties, and redeem retries (2.4.0)

Additive; nothing existing changed. `track(['app_open'])` works as before.

```dart
final app = CloudApp.fromConfig(config, version: '1.6.2+38');
await app.trackEvents([
  const CloudEvent('app_open'),
  const CloudEvent('purchase', {'plan': 'pro', 'trial': true}),
], installationKey: installationKey);   // the same secret per installation as for licenses
```

At most 25 events per call and 5 flat properties each (string up to 64 characters, number or bool); bad names or properties
throw `ArgumentError` before sending. The app version is sent when it is a dotted number with an optional `+build`. With the
installation key the console shows daily active installations, unique installations per event, retention and funnels; the
server stores only an HMAC of the key. **Properties need a server from 23 Dec 2026 (commit 4407532) or later**: an older
server answers `invalid_event` (422) to an event with properties. Plain events are fine on any server.

`CloudLicenses.redeem` is now safe to retry after a network error: it sends an `Idempotency-Key` derived from the code and the
installation (or account), and on `invalid_invite` it checks the license before throwing, so a code this installation already
redeemed is not reported as wrong. No change is needed in the app. (2.4.1: if that check itself fails, the original
`invalid_invite` is still what the app receives.)

### Persistent config cache (2.5.0)

Implement `CloudConfigStorage` from `elmahdi_cloud_app.dart` using app-private storage. Return null from `read(key)` for a missing key. Replace the string atomically on `write(key, value)` and delete it for a null value. Pass the adapter to either CloudApp constructor.

```dart
final app = CloudApp.fromConfig(config, version: '1.6.2',
    configStorage: storage, maxStale: const Duration(minutes: 15));
final result = await app.config();
```

Every call requests config. A 200 replaces the stored result and a 304 refreshes its validation time. During a timeout, HTTP client failure or 5xx response, a previously validated result can be used up to `maxStale` after validation, including across restarts. The default is zero (no outage fallback). A 429 or denial still reaches the caller. Other 4xx responses clear the entry. Missing or unreadable entries require a successful fetch.

The opaque key separates API origin, project, environment, app, public key, platform, version and optional installation targeting value. Use a non-secret targeting identifier because that value goes in the config URL. Choose a short window since maintenance and forced-update decisions can change. License checks and mutations remain online.
