#!/usr/bin/env bash
# Build the two private browser packages without changing their source checkouts.
set -euo pipefail
cd "$(dirname "$0")/.."
dest="$PWD/local-packages/vaulter"
mkdir -p "$dest"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
for path in vaulter/packages/vue vaulter-collaboration/packages/vue-collaboration; do
  mkdir -p "$work/$(dirname "$path")"
  cp -R "../.private-vendor/$path" "$work/$path"
  (
    cd "$work/$path"
    # Monorepo path aliases would otherwise leak source paths into dist/*.d.ts.
    node -e "const fs=require('node:fs');const t=require('./tsconfig.json');delete t.compilerOptions.paths;t.include=['src'];fs.writeFileSync('tsconfig.json',JSON.stringify(t))"
    npm install --legacy-peer-deps --ignore-scripts --no-audit --no-fund
    ./node_modules/.bin/vite build
    test -f dist/index.d.ts
    npm pack --silent --pack-destination "$dest"
  )
done
pnpm install --no-frozen-lockfile --ignore-scripts
