# Dart SDK: monorepo and its own repository

- **Source of truth:** `sdk/dart` in this repository (package `elmahdi_cloud`, version in `sdk/dart/pubspec.yaml`).
- **Mirror:** the private repository `almhdy24/elmahdi-cloud-dart`, created with `git subtree split -P sdk/dart` so it keeps the history of that folder. Its CI (`sdk/dart/.github/workflows/ci.yml`) runs `dart pub get`, `dart analyze` and every `test/*.dart` script except `live.dart`.

## Publish a change
1. Change the SDK, bump `version` in `sdk/dart/pubspec.yaml`, add a `CHANGELOG.md` entry, commit on `main`.
2. `tools/sync-dart-sdk.sh --tag vX.Y.Z` (it runs `git subtree split` and pushes the split commit to `main` of the SDK repository plus the tag). Subtree split is deterministic, so repeated runs only add new commits.
3. Never commit directly in the SDK repository: the next sync would be rejected as non-fast-forward. If you must, `git subtree pull -P sdk/dart git@github.com:almhdy24/elmahdi-cloud-dart.git main` first.

## How Waraqatak depends on the SDK today
A vendored copy: `elmahdi_cloud: path: packages/elmahdi_cloud` in `pubspec.yaml` of the Waraqatak repository (on `main`, `feat/elmahdi-cloud-sdk`, `feat/cloud-on-main`, `release/cloud-sdk-prep`). The branch `feat/analytics-sdk` has no Cloud dependency. Nothing here changes that.

## Possible later change (not implemented)
Waraqatak could depend on the Git repository (`git: {url: ..., ref: v2.3.0}`). Because the SDK repository is **private** and the Waraqatak repository is **public**, its public CI could not fetch the dependency without a secret. Options: a read-only deploy key stored as an Actions secret (secrets are not available to pull requests from forks, so those builds would fail), a vendored copy refreshed by a script (today's approach), or a published package in a private registry. Decide before changing any pubspec.
