FROM node:26.13.1-alpine AS builder
WORKDIR /build

RUN npm install -g pnpm@9.15.0

COPY architecture/manifests/private-packages.json /architecture/manifests/
COPY frontend/package.json frontend/pnpm-lock.yaml ./
COPY frontend/scripts/sync-packages.mjs ./scripts/

# A workstation can reuse verified archives. A fresh clone fetches the same commits.
RUN --mount=type=bind,source=frontend,target=/source \
    --mount=type=cache,target=/root/.local/share/pnpm/store \
    if [ -d /source/local-packages ]; then cp -R /source/local-packages ./; fi && \
    (node scripts/sync-packages.mjs --check || apk add --no-cache git) && \
    npm_config_fetch_retries=6 npm_config_fetch_retry_mintimeout=1500 npm_config_fetch_retry_maxtimeout=12000 pnpm bootstrap

COPY frontend/ .

ARG FLEXCRM_VERTICALS=""
RUN pnpm exec nuxt prepare && pnpm generate

FROM nginx:1.27-alpine AS runtime

RUN apk add --no-cache curl \
    && mkdir -p /var/cache/nginx /run /tmp /usr/share/nginx/html \
    && chown -R 10001:10001 /var/cache/nginx /run /tmp /usr/share/nginx/html

COPY frontend/docker/nginx.frontend.conf /etc/nginx/nginx.conf
COPY --from=builder --chown=10001:10001 /build/.output/public /usr/share/nginx/html

USER 10001:10001
EXPOSE 8080

HEALTHCHECK --interval=15s --timeout=5s --retries=3 \
  CMD curl -fsS http://127.0.0.1:8080/up >/dev/null || exit 1

CMD ["nginx", "-c", "/etc/nginx/nginx.conf", "-g", "daemon off;"]
