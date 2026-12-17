#!/usr/bin/env bash
set -euo pipefail
NUXT_TELEMETRY_DISABLED=1 ./node_modules/.bin/nuxt generate >build.log 2>&1
./node_modules/.bin/vue-tsc --noEmit --skipLibCheck
python3 -m http.server 49197 --bind 127.0.0.1 --directory .output/public >http.log 2>&1 &
server=$!
trap 'kill "$server"' EXIT
node probe.mjs
