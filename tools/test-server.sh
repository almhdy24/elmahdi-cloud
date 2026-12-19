#!/bin/sh
cd "$(dirname "$0")/../api.almhdy24.com"
EC_PREVIEW=test env 'app.baseURL=http://127.0.0.1:8789/' 'app.forceGlobalSecureRequests=false' php -S 127.0.0.1:8789 -t public public/index.php > ../test/server.log 2>&1
