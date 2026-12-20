# App config files (like google-services.json)

After you register an app or create a new public key, the console offers a **config file** for the app's platform. It holds the app's identity and its **public** key, so the app needs one asset instead of five strings.

## Where it comes from

The console keeps only a hash of every key, so a file can be made only **while the public key is on screen**: right after registering an app (Apps > Add app, last step) and right after creating or rotating a public key (API keys). The file is built in the browser from data already in that dialog; no new server route exists and nothing is sent anywhere. To get a new file later, rotate the key.

| Platform | File name | Where it goes |
|---|---|---|
| Android | `elmahdi-services.json` | `assets/` (list it under `flutter: assets:` in `pubspec.yaml`; native Android: `app/src/main/assets/`) |
| iOS, macOS | `ElmahdiCloud-Info.json` | Runner target (Copy Bundle Resources), or a Flutter asset |
| Web | `elmahdi-config.json` | served next to the page, plus a ready `<script type="module">` snippet |
| Windows, Linux, other | `elmahdi-config.json` | any asset path |
| Server | no file | server apps use a server key from your own server |

## Format, `version: 1`

```json
{
  "version": 1,
  "kind": "elmahdi-cloud-app-config",
  "project": "my-project",
  "environment": "prod",
  "app": "my-app",
  "platform": "android",
  "client_id": "com.example.my-app",
  "api_base": "https://api.almhdy24.com/api/v1/",
  "public_key": "ecp_<64 lowercase hex>",
  "services": ["config", "auth", "database"],
  "scopes": ["auth.start", "config.read", "documents.read"],
  "generated_at": "2026-12-20T10:00:00.000Z"
}
```

- `project`, `environment`, `app`: IDs (`^[a-z][a-z0-9-]{1,39}$`).
- `platform`: `android ios macos web windows linux other`.
- `client_id`: package name (Android), bundle ID (iOS, macOS), origin (Web, `https://host[:port]`), otherwise the client text registered with the app.
- `api_base`: the API root the console itself uses (`.../api/v1/`). https only; `http://127.0.0.1` or `localhost` is allowed for local testing.
- `public_key`: `ecp_` plus 64 lowercase hex characters. **A server key (`ecs_`) is never written and never read.**
- `services`: the environment's enabled services at the time (`config auth database storage licenses`).
- `scopes`: the scopes the app holds, sorted, without the server-only scopes `mail.send` and `licenses.manage`.
- `generated_at`: ISO 8601, UTC.

A reader must ignore unknown extra fields (a later minor addition) and refuse any other `version`. Changing a field's meaning will bump `version`.

## Security notes

The file is not secret in the way a server key is (a public key already ships inside the app), but do not commit a production file to a public repository: anyone holding the key can call the app's routes within its scopes and daily limits. Web: the API checks the browser `Origin` against the registered origin. The console refuses to build a file from a server key; the Dart reader refuses it too.

## Dart (package `elmahdi_cloud`)

```dart
import 'package:flutter/services.dart' show rootBundle;
import 'package:elmahdi_cloud/elmahdi_cloud.dart';
import 'package:elmahdi_cloud/elmahdi_cloud_app.dart';

final config = CloudConfig.fromJson(await rootBundle.loadString('assets/elmahdi-services.json'));
final cloud = CloudApp.fromConfig(config, version: '1.0.0');
```

`CloudConfig.fromJson(String)` / `fromMap(Map)` throw `CloudConfigError` (an `ArgumentError`, with `.reason`): `invalid_json`, `unsupported_version`, `missing_field`, `invalid_field`, `server_key`, `invalid_key`, `server_scope`. `CloudApp`, `CloudAuth`, `CloudLicenses`, `CloudPush`, `CloudFeedback` and `CloudBackup` (`CloudBackup.fromConfig(config, auth)`) each have a `.fromConfig(config, ...)` constructor; they call the address in the file (`config.origin`). Tests: `dart run test/config.dart`.

## Where it is built

`panel.almhdy24.com/src/cloudConfig.ts` (pure functions: `buildConfig`, `serialize`, `parseConfig`, identity checks, snippets), used by `components/ConfigFiles.vue` (Download = Blob + anchor, Copy) inside the key dialog and the Add-app wizard (`components/AddAppWizard.vue`). The CSP in `static/.htaccess` needs no change: no inline script or style, no eval, the download is a Blob link.

## Scopes and presets

`feedback.write` and `backup.use` are public-key scopes, so a config file may carry them (only `mail.send` and `licenses.manage` are refused). `backup.use` needs the Authentication service (`auth`) in the environment: the console's Add-app wizard and key dialog report it as a missing service. Console presets: *With feedback* (`config.read`, `flags.read`, `feedback.write`) and *With accounts and cloud backup* (`config.read`, `auth.start`, `backup.use`).
