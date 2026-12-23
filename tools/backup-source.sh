#!/bin/sh
# One-command local safety net: a timestamped tar.gz of the SOURCE tree, so it can be copied off the phone.
# Usage: tools/backup-source.sh [output-directory]      (default: ../elmahdi-source-backups)
# Excludes secrets and bulk: .env files, private/, writable/, SQLite and backup files, keys, vendor, node_modules, dist, dist-zip, logs.
# Also writes a git bundle (every branch and tag, the whole history) next to it, because a linked worktree has no .git directory of its own.
# Never uploads anything.
set -eu
cd "$(dirname "$0")/.."
root=$(basename "$(pwd)")
out=${1:-../elmahdi-source-backups}
mkdir -p "$out"
stamp=$(date -u +%Y%m%d-%H%M%S)
file="$out/$root-$stamp.tar.gz"
umask 077
tar -czf "$file" \
  --exclude='node_modules' --exclude='vendor' --exclude='dist' --exclude='dist-zip' --exclude='release' \
  --exclude='private' --exclude='writable' --exclude='.env' --exclude='.env.*' --exclude='*.env' \
  --exclude='*.sqlite' --exclude='*.sqlite-wal' --exclude='*.sqlite-shm' --exclude='*.db' --exclude='*.backup' --exclude='*.bak' \
  --exclude='*.pem' --exclude='*.key' --exclude='*.p12' --exclude='*.jks' --exclude='*.keystore' --exclude='service-account*.json' \
  --exclude='*.log' --exclude='*.tmp' --exclude='*.zip' \
  -C .. "$root"
( cd "$out" && sha256sum "$(basename "$file")" > "$(basename "$file").sha256" )
bytes=$(wc -c < "$file")
echo "Wrote $file ($bytes bytes) and $file.sha256"
# Safety check: the archive must contain no excluded secret-bearing path.
if tar -tzf "$file" | grep -E '(^|/)(private/|writable/|\.env($|\.)|[^/]*\.(sqlite|pem|key|jks|keystore|p12)$)' >/dev/null; then
  echo "ERROR: a secret-bearing path is inside the archive. Deleting it." >&2
  rm -f "$file" "$file.sha256"
  exit 1
fi
if git rev-parse --git-dir >/dev/null 2>&1; then
  git bundle create "$out/$root-$stamp.bundle" --all >/dev/null 2>&1 && ( cd "$out" && sha256sum "$root-$stamp.bundle" > "$root-$stamp.bundle.sha256" ) \
    && echo "Wrote $out/$root-$stamp.bundle (all branches). Restore with: git clone $root-$stamp.bundle restored"
fi
echo "Checked: no private/, writable/, .env, key or database file inside."
echo "Copy it off the phone (cloud drive, USB or adb pull), then verify with: sha256sum -c $(basename "$file").sha256"
