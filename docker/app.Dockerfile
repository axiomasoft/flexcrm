# syntax=docker/dockerfile:1.7
# FlexCRM Multi-Stage Hardened PHP 8.6 + Nginx + Worker + Embedded Renderer Dockerfile (S10, FM-22)

ARG PHP_VERSION=8.6-fpm-bookworm
ARG NODE_VERSION=26.13.1
ARG TYPST_VERSION=0.13.1

# ── 1. Shared PHP 8.6 Base (all 14 mandatory extensions + phpredis + OPcache) ─────────
FROM php:${PHP_VERSION} AS php-base

RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        git \
        libfreetype6-dev \
        libicu-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libpq-dev \
        libsodium-dev \
        libwebp-dev \
        libxml2-dev \
        libzip-dev \
        pkg-config \
        unzip \
        zlib1g-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        exif \
        gd \
        intl \
        opcache \
        pcntl \
        pdo_pgsql \
        pgsql \
        sockets \
        zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && php -r 'foreach (["pdo_pgsql","pgsql","bcmath","sodium","zip","xmlreader","libxml","mbstring","zlib","intl","gd","exif","sockets","pcntl","Zend OPcache","redis"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "Missing PHP extension: $e\n"); exit(1); } }' \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

RUN groupadd --gid 10001 appuser \
    && useradd --uid 10001 --gid 10001 --create-home --shell /usr/sbin/nologin appuser \
    && mkdir -p /var/cache/opcache /var/lib/flexcrm/storage /run/php-fpm /run/secrets \
    && chown -R 10001:10001 /var/cache/opcache /var/lib/flexcrm

COPY docker/php/*.ini /usr/local/etc/php/conf.d/
COPY docker/scripts/init-storage.php /usr/local/bin/init-storage.php
RUN chmod 0755 /usr/local/bin/init-storage.php

# ── 2. Immutable Per-Cell Composer Build + OPcache Pre-Warming ───────────────────────
FROM php-base AS cell-builder

COPY --from=composer:2.8 /usr/bin/composer /usr/bin/composer

ARG CELL=crm-core
ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MIRROR_PATH_REPOS=1 \
    COMPOSER_NO_INTERACTION=1

WORKDIR /opt/flexcrm
COPY packages/ ./packages/
COPY contracts/ ./contracts/
COPY architecture/ ./architecture/
COPY modules/ ./modules/
COPY .private-vendor/ ./.private-vendor/
COPY apps/ ./apps/

RUN case "${CELL}" in \
      control-plane|crm-core|office-files|comms-social|ai-gateway) ;; \
      *) echo "Invalid CELL=${CELL}" >&2; exit 1 ;; \
    esac \
    && find /opt/flexcrm/apps -mindepth 1 -maxdepth 1 -type d ! -name "${CELL}" -exec rm -rf {} + \
    && if [ "${CELL}" = "crm-core" ]; then \
         find /opt/flexcrm/modules -mindepth 1 -maxdepth 1 -type d ! -name "${CELL}" ! -name "verticals" -exec rm -rf {} +; \
       else \
         find /opt/flexcrm/modules -mindepth 1 -maxdepth 1 -type d ! -name "${CELL}" -exec rm -rf {} +; \
       fi \
    && cd "/opt/flexcrm/apps/${CELL}" \
    && composer install --no-dev --prefer-dist --classmap-authoritative \
    && php -d opcache.file_cache_read_only=0 -r ' \
        $dirs = ["/opt/flexcrm/apps/'"${CELL}"'/vendor", "/opt/flexcrm/packages", "/opt/flexcrm/modules"]; \
        foreach ($dirs as $dir) { \
            if (!is_dir($dir)) continue; \
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir)); \
            foreach ($it as $f) { \
                if ($f->isFile() && $f->getExtension() === "php") { @opcache_compile_file($f->getPathname()); } \
            } \
        } \
    ' \
    && rm -rf "/opt/flexcrm/apps/${CELL}/storage" \
    && ln -s /var/lib/flexcrm/storage "/opt/flexcrm/apps/${CELL}/storage" \
    && chown -R 10001:10001 /opt/flexcrm /var/cache/opcache

# ── 3. HTTP FPM + Nginx Runtime Base ─────────────────────────────────────────────────
FROM php-base AS php-fpm-base

RUN apt-get update && apt-get install -y --no-install-recommends nginx \
    && rm -rf /var/lib/apt/lists/* \
    && mkdir -p /run/nginx /tmp/nginx /var/cache/nginx \
    && chown -R 10001:10001 /run/nginx /tmp/nginx /var/cache/nginx /var/log/nginx

COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf

RUN printf '%s\n' \
    '[global]' \
    'pid = /run/php-fpm/php-fpm.pid' \
    'error_log = /proc/self/fd/2' \
    'daemonize = no' \
    'process_control_timeout = 25s' \
    'include=/usr/local/etc/php-fpm.d/*.conf' \
    > /usr/local/etc/php-fpm.conf \
    && rm -f /usr/local/etc/php-fpm.d/www.conf.default /usr/local/etc/php-fpm.d/zz-docker.conf \
    && printf '%s\n' \
    '[www]' \
    'listen = /run/php-fpm/www.sock' \
    'listen.mode = 0660' \
    'pm = dynamic' \
    'pm.max_children = ${FLEXCRM_FPM_MAX_CHILDREN}' \
    'pm.start_servers = 2' \
    'pm.min_spare_servers = 1' \
    'pm.max_spare_servers = 4' \
    'pm.max_requests = 1' \
    'clear_env = no' \
    'catch_workers_output = yes' \
    'decorate_workers_output = no' \
    > /usr/local/etc/php-fpm.d/www.conf

RUN printf '%s\n' \
    '#!/usr/bin/env bash' \
    'set -euo pipefail' \
    'mkdir -p /run/php-fpm /run/nginx /tmp/nginx/client_body /tmp/nginx/proxy /tmp/nginx/fastcgi /tmp/nginx/uwsgi /tmp/nginx/scgi' \
    'php-fpm -F &' \
    'FPM_PID=$!' \
    'nginx -g "daemon off;" &' \
    'NGX_PID=$!' \
    'graceful_quit() {' \
    '  kill -QUIT "$NGX_PID" 2>/dev/null || true' \
    '  kill -QUIT "$FPM_PID" 2>/dev/null || true' \
    '  wait "$NGX_PID" 2>/dev/null || true' \
    '  wait "$FPM_PID" 2>/dev/null || true' \
    '  exit 0' \
    '}' \
    'trap graceful_quit SIGQUIT SIGTERM' \
    'wait -n "$FPM_PID" "$NGX_PID"' \
    'graceful_quit' \
    > /usr/local/bin/flexcrm-http-entrypoint \
    && chmod 0755 /usr/local/bin/flexcrm-http-entrypoint

# ── 4. Immutable Per-Cell HTTP Target ────────────────────────────────────────────────
FROM php-fpm-base AS cell-http
ARG CELL=crm-core
ENV FLEXCRM_CELL=${CELL} \
    FLEXCRM_PHP_MEMORY_LIMIT=160M \
    FLEXCRM_FPM_MAX_CHILDREN=8

COPY --from=cell-builder --chown=10001:10001 /opt/flexcrm /opt/flexcrm
COPY --from=cell-builder --chown=10001:10001 /var/cache/opcache /var/cache/opcache
RUN ln -s "/opt/flexcrm/apps/${CELL}" /app

WORKDIR /app
USER 10001:10001
EXPOSE 8080
STOPSIGNAL SIGQUIT
CMD ["/usr/local/bin/flexcrm-http-entrypoint"]

# ── 5. Immutable Per-Cell CLI Worker Target ──────────────────────────────────────────
FROM php-base AS cell-worker
ARG CELL=crm-core
ENV FLEXCRM_CELL=${CELL} \
    FLEXCRM_PHP_MEMORY_LIMIT=256M

COPY --from=cell-builder --chown=10001:10001 /opt/flexcrm /opt/flexcrm
COPY --from=cell-builder --chown=10001:10001 /var/cache/opcache /var/cache/opcache
RUN ln -s "/opt/flexcrm/apps/${CELL}" /app

WORKDIR /app
USER 10001:10001
STOPSIGNAL SIGTERM
ENTRYPOINT ["php", "/app/artisan"]
CMD ["queue:work", "--tries=3"]

# ── 6. Office-Files Embedded Renderer Worker (Node >= 26.13.1 + libatomic1 + Typst + LO >= 26.2.7) ─
FROM php-base AS office-files-worker
ARG NODE_VERSION=26.13.1
ARG TYPST_VERSION=0.13.1
ENV FLEXCRM_CELL=office-files \
    FLEXCRM_PHP_MEMORY_LIMIT=256M \
    FLEXCRM_MAX_CONCURRENT_RENDERERS=2

# Node.js >= 26.13.1 + libatomic1 (FM-22) + hardened LibreOffice >= 26.2.7 + Typst (Apache-2.0)
RUN apt-get update && apt-get install -y --no-install-recommends \
        libatomic1 \
        libreoffice-core-nogui \
        libreoffice-writer-nogui \
        libreoffice-calc-nogui \
        fonts-dejavu-core \
        fonts-liberation \
        xz-utils \
    && ARCH="$(dpkg --print-architecture)" \
    && NODE_ARCH="$( [ "$ARCH" = "arm64" ] && echo arm64 || echo x64 )" \
    && curl -fsSL "https://nodejs.org/dist/v${NODE_VERSION}/node-v${NODE_VERSION}-linux-${NODE_ARCH}.tar.xz" -o /tmp/node.tar.xz \
    && tar -xJf /tmp/node.tar.xz -C /usr/local --strip-components=1 \
    && rm -f /tmp/node.tar.xz \
    && node -e "const v=process.versions.node.split('.').map(Number); if(v[0]<26||(v[0]===26&&v[1]<13)||(v[0]===26&&v[1]===13&&v[2]<1)) process.exit(1);" \
    && TYPST_ARCH="$( [ "$ARCH" = "arm64" ] && echo aarch64-unknown-linux-musl || echo x86_64-unknown-linux-musl )" \
    && curl -fsSL "https://github.com/typst/typst/releases/download/v${TYPST_VERSION}/typst-${TYPST_ARCH}.tar.xz" -o /tmp/typst.tar.xz \
    && tar -xJf /tmp/typst.tar.xz -C /tmp \
    && install -m 0755 "/tmp/typst-${TYPST_ARCH}/typst" /usr/local/bin/typst \
    && rm -rf /tmp/typst* /var/lib/apt/lists/*

# Enforce LibreOffice MacroSecurityLevel=4 (block all macros) & disable remote referer links
RUN mkdir -p /etc/libreoffice/registry \
    && printf '%s\n' \
    '<?xml version="1.0" encoding="UTF-8"?>' \
    '<oor:data xmlns:oor="http://openoffice.org/2001/registry" xmlns:xs="http://www.w3.org/2001/XMLSchema">' \
    '  <oor:component-data oor:name="Common" oor:package="org.openoffice.Office">' \
    '    <node oor:name="Security">' \
    '      <node oor:name="Scripting">' \
    '        <prop oor:name="MacroSecurityLevel" oor:type="xs:int"><value>4</value></prop>' \
    '        <prop oor:name="BlockUntrustedRefererLinks" oor:type="xs:boolean"><value>true</value></prop>' \
    '      </node>' \
    '    </node>' \
    '  </oor:component-data>' \
    '</oor:data>' \
    > /etc/libreoffice/registry/flexcrm-hardening.xcd \
    && printf '%s\n' \
    '#!/usr/bin/env bash' \
    'set -euo pipefail' \
    'PROFILE_DIR="$(mktemp -d /tmp/lo-profile-XXXXXX)"' \
    'trap "rm -rf \"$PROFILE_DIR\"" EXIT' \
    'exec soffice --headless --norestore --nolockcheck --nodefault "-env:UserInstallation=file://${PROFILE_DIR}" "$@"' \
    > /usr/local/bin/flexcrm-soffice \
    && chmod 0755 /usr/local/bin/flexcrm-soffice

COPY --from=cell-builder --chown=10001:10001 /opt/flexcrm /opt/flexcrm
COPY --from=cell-builder --chown=10001:10001 /var/cache/opcache /var/cache/opcache
RUN test -d /opt/flexcrm/apps/office-files \
    && cd /opt/flexcrm/.private-vendor/vaulter-editor-pro \
    && npm ci --ignore-scripts --workspace @vaulter/editor-pro-docx --include-workspace-root=false \
    && npm run build --workspace @vaulter/editor-pro-docx \
    && npm prune --omit=dev --ignore-scripts --workspace @vaulter/editor-pro-docx --include-workspace-root=false \
    && chown -R 10001:10001 /opt/flexcrm/.private-vendor/vaulter-editor-pro \
    && ln -s /opt/flexcrm/apps/office-files /app

WORKDIR /app
USER 10001:10001
STOPSIGNAL SIGTERM
ENTRYPOINT ["php", "/app/artisan"]
CMD ["queue:work", "--tries=3"]

# ── 7. Laravel Reverb WebSocket Broker Target (PHP 8.6 + ext-uv, :8081) ──────────────
FROM php-base AS reverb
ENV FLEXCRM_CELL=comms-social \
    FLEXCRM_PHP_MEMORY_LIMIT=256M \
    REVERB_SCALING_ENABLED=true \
    REVERB_PORT=8081

RUN apt-get update && apt-get install -y --no-install-recommends libuv1-dev \
    && pecl install uv \
    && docker-php-ext-enable uv \
    && php -m | grep -qx uv \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=cell-builder --chown=10001:10001 /opt/flexcrm /opt/flexcrm
COPY --from=cell-builder --chown=10001:10001 /var/cache/opcache /var/cache/opcache
RUN test -d /opt/flexcrm/apps/comms-social \
    && ln -s /opt/flexcrm/apps/comms-social /app

WORKDIR /app
USER 10001:10001
EXPOSE 8081
STOPSIGNAL SIGTERM
ENTRYPOINT ["php", "/app/artisan"]
CMD ["reverb:start", "--host=0.0.0.0", "--port=8081"]
