#!/bin/sh
# tools/backup-source.sh keeps sources and drops every secret-bearing or bulky path. Runs on a throw-away repository.
set -eu
here=$(cd "$(dirname "$0")/.." && pwd)
t=$(mktemp -d); trap 'rm -rf "$t"' EXIT
mkdir -p "$t/proj/tools" "$t/proj/src" "$t/proj/private/prod" "$t/proj/writable/cloud" "$t/proj/node_modules/x" "$t/proj/vendor/v" "$t/out"
cp "$here/tools/backup-source.sh" "$t/proj/tools/"
echo code > "$t/proj/src/a.php"; echo SECRET=1 > "$t/proj/.env"; echo SECRET=2 > "$t/proj/src/.env.production"
echo s > "$t/proj/private/prod/owner.php"; echo d > "$t/proj/writable/cloud/control.sqlite"; echo k > "$t/proj/src/signing.pem"
echo n > "$t/proj/node_modules/x/i.js"; echo v > "$t/proj/vendor/v/a.php"; echo b > "$t/proj/src/x.backup"
( cd "$t/proj" && git init -q && git add src tools && git -c user.email=t@t -c user.name=t commit -qm init )
sh "$t/proj/tools/backup-source.sh" "$t/out" >/dev/null
tgz=$(ls "$t"/out/*.tar.gz); list=$(tar -tzf "$tgz")
echo "$list" | grep -q 'src/a.php' || { echo FAIL source missing; exit 1; }
echo "$list" | grep -q 'tools/backup-source.sh' || { echo FAIL tools missing; exit 1; }
if echo "$list" | grep -E 'private/|writable/|\.env|\.sqlite|\.pem|\.backup|node_modules|vendor/'; then echo FAIL secret or bulk path archived; exit 1; fi
( cd "$t/out" && sha256sum -c ./*.tar.gz.sha256 >/dev/null ) || { echo FAIL checksum; exit 1; }
git bundle verify "$t"/out/*.bundle >/dev/null 2>&1 || { echo FAIL bundle; exit 1; }
echo "PASS source backup: sources and history kept, secrets and bulk excluded, checksum written"
