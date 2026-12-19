#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
umask 077
test -f panel.almhdy24.com/dist/index.html || { echo "Run npm run build in panel.almhdy24.com first" >&2; exit 1; }
php -S 127.0.0.1:8787 -t panel.almhdy24.com/dist >test/panel.log 2>&1 &
panel=$!
php -S 127.0.0.1:8790 -t demo/public >test/demo.log 2>&1 &
demo=$!
trap 'kill "$demo" "$panel" 2>/dev/null || true' EXIT
cd api.almhdy24.com
EC_PREVIEW=local env 'app.baseURL=http://127.0.0.1:8788/' 'app.forceGlobalSecureRequests=false' php -S 127.0.0.1:8788 -t public public/index.php >../test/api.log 2>&1
