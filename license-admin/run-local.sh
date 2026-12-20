#!/bin/sh
# Starts the license admin on http://127.0.0.1:3000 (this phone only).
cd "$(dirname "$0")" || exit 1
grep -q '^CLOUD_SERVER_KEY=ecs_' .env || { echo "Put your ecs_ server key in .env (CLOUD_SERVER_KEY=...) first." >&2; exit 1; }
exec node server.js
