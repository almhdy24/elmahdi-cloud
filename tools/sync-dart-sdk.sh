#!/bin/sh
# Pushes the history of sdk/dart to the private SDK repository (docs/SDK_SYNC.md).
# Usage: tools/sync-dart-sdk.sh [--tag vX.Y.Z]     Run from a clean checkout of the branch that holds the SDK changes (normally main).
set -eu
cd "$(git rev-parse --show-toplevel)"
REMOTE=${SDK_REMOTE:-git@github.com:almhdy24/elmahdi-cloud-dart.git}
PREFIX=sdk/dart
test -z "$(git status --porcelain -- $PREFIX)" || { echo "Commit or stash changes in $PREFIX first." >&2; exit 1; }
version=$(sed -n 's/^version: //p' $PREFIX/pubspec.yaml | head -1)
echo "SDK version in pubspec: $version"
split=$(git subtree split -P $PREFIX HEAD)
echo "Split commit: $split"
git push "$REMOTE" "$split:refs/heads/main"
if [ "${1:-}" = "--tag" ]; then
  tag=${2:?give a tag such as v$version}
  git push "$REMOTE" "$split:refs/tags/$tag"
fi
echo "Done. Nothing in this repository changed."
