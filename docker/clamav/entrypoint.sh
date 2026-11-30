#!/usr/bin/env bash
set -euo pipefail

data=/var/lib/clamav-data
scans=/tmp/scans
clamd_config=/etc/clamav/clamd.conf
freshclam_config=/etc/clamav/freshclam.conf

version="$(clamd --version)"
if [[ ! "$version" =~ ClamAV[[:space:]]([0-9]+\.[0-9]+\.[0-9]+) ]]; then
    echo '[clamav] Cannot determine daemon version.' >&2
    exit 1
fi
if [[ "$(printf '%s\n' 1.5.5 "${BASH_REMATCH[1]}" | sort -V | head -n1)" != 1.5.5 ]]; then
    echo "[clamav] ${BASH_REMATCH[1]} is below the minimum version 1.5.5." >&2
    exit 1
fi
if [[ ! -w "$data" || ! -w "$scans" || "$(stat -f -c %T "$scans")" == tmpfs ]]; then
    echo '[clamav] Provision writable database and disk-backed scan volumes before startup.' >&2
    exit 1
fi

export TMPDIR="$scans"
if [[ ! -f "$data/main.cvd" && ! -f "$data/main.cld" ]]; then
    # The upstream full image ships signed databases for a cold start.
    for seed in /var/lib/clamav/*.cvd /var/lib/clamav/*.cld /var/lib/clamav/*.sign; do
        if [[ -f "$seed" ]]; then
            install -m 0644 "$seed" "$data/${seed##*/}"
        fi
    done
fi
if [[ ! -f "$data/main.cvd" && ! -f "$data/main.cld" ]]; then
    if [[ "${CLAMAV_OFFLINE:-false}" == true ]]; then
        echo '[clamav] Offline startup requires a seeded signature database.' >&2
        exit 1
    fi
    # The first download happens before the daemon and therefore cannot notify it.
    init_config="$(mktemp "$scans/freshclam.XXXXXX")"
    trap 'rm -f "$init_config"' EXIT
    sed '/^NotifyClamd[[:space:]]/d' "$freshclam_config" >"$init_config"
    freshclam --stdout --config-file="$init_config"
    rm -f "$init_config"
    trap - EXIT
fi

if [[ "${CLAMAV_OFFLINE:-false}" == true ]]; then
    exec clamd --foreground --config-file="$clamd_config"
fi

clamd --foreground --config-file="$clamd_config" &
clamd_pid=$!
freshclam --daemon --foreground --stdout --config-file="$freshclam_config" &
freshclam_pid=$!
trap 'kill "$clamd_pid" "$freshclam_pid" 2>/dev/null || true; wait || true' EXIT
trap 'exit 0' TERM INT
wait -n "$clamd_pid" "$freshclam_pid"
exit 1
