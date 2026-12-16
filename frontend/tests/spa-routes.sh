#!/usr/bin/env bash
set -euo pipefail

origin="${1:-http://127.0.0.1:${DEV_EDGE_PORT:-8088}}"

# A generated route must serve HTML directly, even behind a different public port.
for path in / /login '/login?redirect=%2Fmessenger' /login/ /messenger; do
  result=$(curl --silent --show-error --max-time 10 --output /dev/null \
    --write-out '%{http_code} %{content_type} %{redirect_url}' "${origin%/}$path")
  printf '%s -> %s\n' "$path" "$result"
  [[ "$result" == "200 text/html"* ]] || exit 1
done
