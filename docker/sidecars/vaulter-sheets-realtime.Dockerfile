# syntax=docker/dockerfile:1.7
# Vaulter Sheets Realtime sidecar (Node >= 26.13.1 + libatomic1, Univer OSS 1.5.2 WS, FM-22)

ARG NODE_VERSION=26.13.1

FROM node:${NODE_VERSION}-bookworm-slim AS build
RUN apt-get update \
    && apt-get install -y --no-install-recommends libatomic1 \
    && rm -rf /var/lib/apt/lists/* \
    && node -e "const v=process.versions.node.split('.').map(Number); if(v[0]<26||(v[0]===26&&v[1]<13)||(v[0]===26&&v[1]===13&&v[2]<1)) process.exit(1);"
WORKDIR /build
COPY .private-vendor/vaulter-sheets/package.json .private-vendor/vaulter-sheets/package-lock.json ./
COPY .private-vendor/vaulter-sheets/packages/runtime/package.json packages/runtime/package.json
COPY .private-vendor/vaulter-sheets/packages/vue/package.json packages/vue/package.json
COPY .private-vendor/vaulter-sheets/packages/realtime/package.json packages/realtime/package.json
COPY .private-vendor/vaulter-sheets/packages/tiptap/package.json packages/tiptap/package.json
COPY .private-vendor/vaulter-sheets/patches/ patches/
COPY .private-vendor/vaulter-sheets/scripts/patch-univer.mjs scripts/patch-univer.mjs
RUN npm ci --ignore-scripts --workspace @vaulter/sheets-runtime --workspace @vaulter/sheets-realtime --include-workspace-root=false
COPY .private-vendor/vaulter-sheets/contracts/ contracts/
COPY .private-vendor/vaulter-sheets/packages/runtime/ packages/runtime/
COPY .private-vendor/vaulter-sheets/packages/realtime/ packages/realtime/
RUN node scripts/patch-univer.mjs \
    && npm run build --workspace @vaulter/sheets-runtime && npm run build --workspace @vaulter/sheets-realtime \
    && npm prune --omit=dev --ignore-scripts --workspace @vaulter/sheets-runtime --workspace @vaulter/sheets-realtime --include-workspace-root=false \
    && node scripts/patch-univer.mjs

FROM node:${NODE_VERSION}-bookworm-slim AS runtime
RUN apt-get update \
    && apt-get install -y --no-install-recommends libatomic1 \
    && rm -rf /var/lib/apt/lists/* \
    && node -e "process.exit(0)"
WORKDIR /app
ENV NODE_ENV=production \
    PORT=3101
COPY --chown=node:node --from=build /build/node_modules/ws/ ./node_modules/ws/
COPY --chown=node:node --from=build /build/packages/realtime/dist/ ./dist/
COPY --chown=node:node --from=build /build/packages/realtime/package.json ./package.json
USER node
EXPOSE 3101
STOPSIGNAL SIGTERM
CMD ["node", "dist/server.js"]
