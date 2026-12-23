# Sync interop test (test only, never deployed)

The real `waraqatak_sync` package (vendored in `waraqatak_sync/`, see `VENDORED_FROM.txt`, contract rc.2) drives the real PHP
relay of this repository under `php -S` with a temporary database. Nothing here is part of the API or the console, and
`tools/zip-guard.py` refuses any zip that contains it.

* `setup.php` builds a throwaway copy of the API tree: project `waraqatak`, environment `prod`, apps `waraqatak` (Android) and
  `waraqatak-windows` (Windows), as the real apps use them, each with a `sync.use` key and trials; the switches on; and the
  owner's sync link `waraqatak-windows` -> `waraqatak` (the real owner action).
* `router.php` is the `php -S` router (forces `EC_ED25519=sodium|gmp`).
* `ctl.php` is what the owner and the clock do between steps (switches with per-app rules, archive/restore, trial expiry,
  ageing licence stamps and batches, retention, unlink).
* `driver/bin/interop.dart` runs the scenario through a small proxy that can drop a connection after the relay stored a push:
  pairing across the two apps, two-way sync, three devices, a multi-part snapshot, `hello_required`, a duplicate push, a dropped
  push, 429, key rotation with key delivery and unlink, kill switches (own app, host, archived host), an expired licence in the
  device's own app, a device offline beyond retention, the owner removing the link. It also checks that the logs hold no keys.

Run (one at a time on a phone; CI runs it with sodium and with GMP):

```sh
cd test/interop/driver && dart pub get
dart run bin/interop.dart ../../.. "$(mktemp -d)" gmp
```

Only 127.0.0.1 is contacted. To update the package: vendor the new tag of `almhdy24/waraqatak-sync` into `waraqatak_sync/`
(lib, pubspec.yaml, analysis_options.yaml, README.md) and update `VENDORED_FROM.txt`.
