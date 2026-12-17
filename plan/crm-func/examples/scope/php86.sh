#!/usr/bin/env bash
set -euo pipefail
opts=()
root=$(git rev-parse --show-toplevel)
for f in "$root"/{apps/files/bootstrap,modules/files,modules/feed/Feed,tools/vendor,modules/crm/Access,vendor,packages,.private-vendor,plan/crm-func/examples/scope} "$HOME/projects/packages"/{azguard/vendor,vaulter,packman,tenant}; do opts+=(-v "$f:$f:ro");done
if [[ "${3:-}" == /tmp/flexcrm-azguard-probe.*/azguard ]];then f=$(dirname "$3"); opts+=(-v "$f:$f:ro");fi
docker run --rm --network none --read-only --cap-drop ALL --security-opt=no-new-privileges --tmpfs /tmp:rw,noexec,nosuid,size=24m --user "$(id -u):$(id -g)" "${opts[@]}" --workdir="$root" --entrypoint php flexcrm-dev-crm-http:latest "$@"

