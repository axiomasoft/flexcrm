#!/usr/bin/env bash
set -euo pipefail

if [[ $# != 7 ]]; then
    printf '%s\n' 'Usage: bash azguard-run.sh AUTOLOAD AZGUARD_REPO AZGUARD_SHA TENANT_REPO TENANT_SHA VAULTER_REPO VAULTER_SHA' >&2
    exit 2
fi

example_dir=$(cd -- "$(dirname -- "$0")" && pwd)
crm_root=$(cd -- "$example_dir/../../../.." && pwd)
probe_dir=$(mktemp -d "${TMPDIR:-/tmp}/flexcrm-azguard-probe.XXXXXX")
trap 'rm -rf -- "$probe_dir"' EXIT

archive_source() {
    local repository=$1 revision=$2 destination=$3
    mkdir -- "$destination"
    git -C "$repository" archive "$revision" | tar -x -C "$destination"
}

archive_source "$2" "$3" "$probe_dir/azguard"
archive_source "$4" "$5" "$probe_dir/tenant"
archive_source "$6" "$7" "$probe_dir/vaulter"
git -C "$4" show "$5:packages/core/tests/Support/RuntimeRig.php" > "$probe_dir/tenant-rig.php"
"${PHP_BIN:-php}" "$example_dir/azguard-probe.php" "$1" "$probe_dir/azguard" "$probe_dir/tenant" "$probe_dir/vaulter" "$probe_dir/tenant-rig.php" "$crm_root"
