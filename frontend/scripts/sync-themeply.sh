#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
FRONTEND_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
THEMEPLY_SRC="${THEMEPLY_SRC:-$(cd "$FRONTEND_DIR/../../packages/themeon" && pwd)}"
DEST_DIR="$FRONTEND_DIR/local-packages/themeply"

if [ ! -f "$THEMEPLY_SRC/scripts/pack-consumer-tarballs.mjs" ]; then
  echo "ERROR: Themeply repository not found at THEMEPLY_SRC=$THEMEPLY_SRC" >&2
  exit 1
fi

rm -rf "$DEST_DIR"
mkdir -p "$DEST_DIR"

echo "Packing @themeply/* tarballs from $THEMEPLY_SRC -> $DEST_DIR"
node "$THEMEPLY_SRC/scripts/pack-consumer-tarballs.mjs" --dest="$DEST_DIR"

for pkg in core colors css vue naive nuxt; do
  if ! ls "$DEST_DIR"/themeply-"$pkg"-*.tgz >/dev/null 2>&1; then
    echo "ERROR: Missing packed tarball for @themeply/$pkg in $DEST_DIR" >&2
    exit 1
  fi
done

echo "Synced @themeply/* tarballs successfully."
