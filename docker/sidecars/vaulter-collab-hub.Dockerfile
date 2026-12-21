# syntax=docker/dockerfile:1.7
# Vaulter Collaboration Hub sidecar (Node >= 26.13.1 + libatomic1, FM-22)

ARG NODE_VERSION=26.13.1

FROM node:${NODE_VERSION}-bookworm-slim AS deps
RUN apt-get update \
    && apt-get install -y --no-install-recommends libatomic1 libstdc++6 \
    && rm -rf /var/lib/apt/lists/* \
    && node -e "const v=process.versions.node.split('.').map(Number); if(v[0]<26||(v[0]===26&&v[1]<13)||(v[0]===26&&v[1]===13&&v[2]<1)) process.exit(1);"
WORKDIR /app
COPY .private-vendor/vaulter-collaboration/packages/hub/package.json .private-vendor/vaulter-collaboration/packages/hub/package-lock.json ./
RUN npm ci --omit=dev --no-audit --no-fund

FROM node:${NODE_VERSION}-bookworm-slim AS runtime
RUN apt-get update \
    && apt-get install -y --no-install-recommends libatomic1 libstdc++6 \
    && rm -rf /var/lib/apt/lists/* \
    && node -e "process.exit(0)"
WORKDIR /app

ENV NODE_ENV=production \
    VAULTER_COLLAB_PORT=1234 \
    VAULTER_COLLAB_MANAGEMENT_HOST=127.0.0.1 \
    VAULTER_COLLAB_MANAGEMENT_PORT=1235 \
    VAULTER_COLLAB_STRICT_PROFILE=true

COPY --chown=node:node --from=deps /app/node_modules ./node_modules
COPY --chown=node:node .private-vendor/vaulter-collaboration/packages/hub/package.json ./
COPY --chown=node:node .private-vendor/vaulter-collaboration/packages/hub/src ./src
COPY --chown=node:node docker/sidecars/canvas-projection.mjs ./canvas-projection.mjs
COPY --chown=node:node docker/sidecars/hub-main.mjs ./hub-main.mjs

USER node
EXPOSE 1234 1235
STOPSIGNAL SIGTERM

HEALTHCHECK --interval=10s --timeout=3s --start-period=10s --retries=3 \
  CMD node -e "fetch('http://127.0.0.1:'+(process.env.VAULTER_COLLAB_MANAGEMENT_PORT||1235)+'/livez').then(r=>process.exit(r.ok?0:1)).catch(()=>process.exit(1))"

ENTRYPOINT ["node", "hub-main.mjs"]
CMD ["serve"]
