# waraqatak_sync

Pure Dart sync engine shared by the Waraqatak Android and Windows apps.
The contract is `docs/SYNC_CONTRACT.md` at the repository root; this
package implements it.

* `SyncEngine`: op log, sealing, verified apply, roster, keys, snapshots.
* `SyncSession`: one session over a `SyncChannel` (LAN or relay).
* `LanServer` / `LanChannel`: encrypted TCP transport (dart:io).
* `RelayChannel` / `RelayHttpClient`: Elmahdi Cloud relay (package:http).
* `SyncStore` / `SyncTxn`: what each app implements over its SQLite.
* `SyncMigration`: the exact migration SQL (see conformance/migration_v1.sql).
* `waraqatakSchemaV1`: the table inventory and sync classes.
* `package:waraqatak_sync/testing.dart`: in-memory store and reference relay.

Protocol 1, sync schema 1. See `lib/src/version.dart`.
