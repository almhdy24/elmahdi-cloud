# Elmahdi Cloud licensing and storage for Dart and Flutter

This client uses the hosted HTTPS API by default. It never needs the owner password, an `ecs_` server key or a signing key. A public `ecp_` key needs `licenses.use`. To obtain account sessions, use the project's auth API with `auth.start`. The client accepts an existing short-lived access token.

Add the extracted directory to your Flutter project using a path dependency.

```yaml
dependencies:
  elmahdi_cloud:
    path: packages/elmahdi_cloud
```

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
final admin = CloudLicenseAdmin(project: 'waraqatak', app: 'waraqatak-api', serverKey: serverKey);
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

final auth = CloudAuth(project: 'waraqatak', environment: 'prod', app: 'mobile', publicKey: 'ecp_...');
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
