#!/usr/bin/env bash
set -euo pipefail

# ClamAV >= 1.5.5 hardened entrypoint (FM-23).
# - NEVER mount over /etc/clamav (verifies signature certs & config are intact).
# - Database resides on /var/lib/clamav-data.
# - Scans buffer to disk-backed /tmp/scans (NEVER tmpfs).

MIN_VERSION="1.5.5"
CLAM_ETC="/etc/clamav"
CLAM_DATA="/var/lib/clamav-data"
CLAM_SCANS="/tmp/scans"

if [ ! -d "$CLAM_ETC" ] || [ ! -f "$CLAM_ETC/clamd.conf" ]; then
  echo "[clamav] ERROR: $CLAM_ETC/clamd.conf missing — never mount over /etc/clamav (FM-23)." >&2
  exit 1
fi

if command -v clamd >/dev/null 2>&1; then
  RAW_VER="$(clamd --version 2>/dev/null || true)"
  VER="$(printf '%s' "$RAW_VER" | sed -nE 's/.*ClamAV ([0-9]+\.[0-9]+\.[0-9]+).*/\1/p' | head -n1)"
  if [ -n "$VER" ] && [ "$(printf '%s\n%s\n' "$MIN_VERSION" "$VER" | sort -V | head -n1)" != "$MIN_VERSION" ]; then
    echo "[clamav] ERROR: ClamAV version $VER is below required $MIN_VERSION." >&2
    exit 1
  fi
fi

mkdir -p "$CLAM_DATA" "$CLAM_SCANS"

if [ ! -w "$CLAM_SCANS" ]; then
  echo "[clamav] ERROR: Disk-backed scan directory $CLAM_SCANS is not writable." >&2
  exit 1
fi

# Verify /tmp/scans is NOT backed by tmpfs (FM-23)
if command -v stat >/dev/null 2>&1; then
  FSTYPE="$(stat -f -c '%T' "$CLAM_SCANS" 2>/dev/null || true)"
  if [ "$FSTYPE" = "tmpfs" ]; then
    echo "[clamav] ERROR: $CLAM_SCANS must be disk-backed, never tmpfs (FM-23)." >&2
    exit 1
  fi
fi

if [ ! -f "$CLAM_DATA/main.cvd" ] && [ ! -f "$CLAM_DATA/main.cld" ]; then
  if [ "${CLAMAV_OFFLINE:-false}" != "true" ] && command -v freshclam >/dev/null 2>&1; then
    freshclam --datadir="$CLAM_DATA" --config-file="$CLAM_ETC/freshclam.conf" --foreground=true || true
  fi
fi

if [ "${CLAMAV_OFFLINE:-false}" != "true" ] && command -v freshclam >/dev/null 2>&1; then
  freshclam --datadir="$CLAM_DATA" --config-file="$CLAM_ETC/freshclam.conf" --daemon &
fi

exec clamd --foreground=true --config-file="$CLAM_ETC/clamd.conf"
