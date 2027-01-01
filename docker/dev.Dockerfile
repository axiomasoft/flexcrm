# syntax=docker/dockerfile:1.7
# FlexCRM Full-Stack Local Dev Image (PHP 8.6 + Nginx + Composer across all cells for template build)

FROM php@sha256:ca011d23187931fef48cac15c66a298cf16ee0bc3b83830ccaa5f0daa699dab3 AS dev-base

RUN set -eu; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        gettext-base \
        git \
        jq \
        libfreetype6 \
        libicu72 \
        libjpeg62-turbo \
        libonig5 \
        libpng16-16 \
        libpq5 \
        libsodium23 \
        libuv1 \
        libwebp7 \
        libwebpdemux2 \
        libwebpmux3 \
        libxml2 \
        libzip4 \
        nginx \
        postgresql-client \
        unzip \
        zlib1g; \
    build_deps="$PHPIZE_DEPS libfreetype6-dev libicu-dev libjpeg62-turbo-dev libonig-dev libpng-dev libpq-dev libsodium-dev libuv1-dev libwebp-dev libxml2-dev libzip-dev pkg-config zlib1g-dev"; \
    apt-get install -y --no-install-recommends $build_deps; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" \
        bcmath \
        exif \
        gd \
        intl \
        mbstring \
        pcntl \
        pdo_pgsql \
        pgsql \
        sockets \
        zip; \
    mkdir -p /tmp/phpredis; \
    curl -fsSL https://github.com/phpredis/phpredis/archive/refs/heads/develop.tar.gz | tar -xz --strip-components=1 -C /tmp/phpredis; \
    cd /tmp/phpredis; \
    phpize; \
    ./configure; \
    make -j"$(nproc)"; \
    make install; \
    docker-php-ext-enable redis; \
    cd /; \
    rm -rf /tmp/phpredis; \
    apt-get purge -y --auto-remove $build_deps; \
    rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2.8 /usr/bin/composer /usr/local/bin/composer

RUN groupadd --gid 10001 appuser \
    && useradd --uid 10001 --gid 10001 --create-home --shell /usr/sbin/nologin appuser \
    && mkdir -p /var/cache/opcache /var/lib/flexcrm/storage /run/php-fpm /run/nginx /tmp/nginx /var/cache/nginx /run/secrets /var/run/flexcrm-progress \
    && chown -R 10001:10001 /var/cache/opcache /var/lib/flexcrm /run/php-fpm /run/nginx /tmp/nginx /var/cache/nginx /var/log/nginx /var/run/flexcrm-progress

COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY docker/php/runtime.ini /usr/local/etc/php/conf.d/runtime.ini
COPY docker/php/fpm-pool.conf.tmpl /usr/local/etc/php-fpm.d/fpm-pool.conf.tmpl
COPY --chmod=0755 docker/php/fpm-entrypoint.sh /usr/local/bin/fpm-entrypoint.sh
COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --chmod=0755 docker/dev/bootstrap-dev.sh /usr/local/bin/flexcrm-dev-bootstrap

RUN set -eu; \
    ln -sf /usr/local/etc/php-fpm.d/fpm-pool.conf.tmpl /usr/local/etc/php-fpm.d/www.conf.tmpl; \
    rm -f /usr/local/etc/php-fpm.d/www.conf.default /usr/local/etc/php-fpm.d/zz-docker.conf /usr/local/etc/php-fpm.d/www.conf; \
    FPM_POOL_PROFILE=strict-1 \
        FPM_ENTRYPOINT_RENDER_ONLY=1 \
        FPM_EFFECTIVE_CONF=/tmp/fpm-pool-effective.conf \
        /usr/local/bin/fpm-entrypoint.sh; \
    cp /tmp/fpm-pool-effective.conf /usr/local/etc/php-fpm.conf; \
    rm -f /tmp/fpm-pool-effective.conf

RUN cat >/usr/local/bin/flexcrm-http-entrypoint <<'SH'
#!/usr/bin/env bash
set -euo pipefail
mkdir -p /run/php-fpm /run/nginx /tmp/nginx/client_body /tmp/nginx/proxy /tmp/nginx/fastcgi /tmp/nginx/uwsgi /tmp/nginx/scgi
export FPM_POOL_PROFILE="${FPM_POOL_PROFILE:-strict-1}"
/usr/local/bin/fpm-entrypoint.sh &
FPM_PID=$!
nginx -g "daemon off;" &
NGX_PID=$!
graceful_quit() {
  kill -QUIT "$NGX_PID" 2>/dev/null || true
  kill -QUIT "$FPM_PID" 2>/dev/null || true
  wait "$NGX_PID" 2>/dev/null || true
  wait "$FPM_PID" 2>/dev/null || true
  exit 0
}
trap graceful_quit SIGQUIT SIGTERM
wait -n "$FPM_PID" "$NGX_PID"
graceful_quit
SH
RUN chmod 0755 /usr/local/bin/flexcrm-http-entrypoint

WORKDIR /opt/flexcrm
ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MIRROR_PATH_REPOS=1 \
    COMPOSER_NO_INTERACTION=1 \
    FLEXCRM_PHP_MEMORY_LIMIT=256M

COPY composer.json ./composer.json
COPY packages/ ./packages/
COPY contracts/ ./contracts/
COPY architecture/ ./architecture/
COPY tools/ ./tools/
COPY modules/ ./modules/
COPY .private-vendor/ ./.private-vendor/
COPY apps/queue-store.php ./apps/queue-store.php
COPY apps/central/ ./apps/central/
COPY apps/crm/ ./apps/crm/
COPY apps/files/ ./apps/files/
COPY apps/messenger/ ./apps/messenger/
COPY apps/feed/ ./apps/feed/
COPY apps/ai/ ./apps/ai/

RUN set -eu; \
    sed -i 's|cedric-anne/php-rrule|rlanvin/php-rrule|g' /opt/flexcrm/apps/*/composer.lock; \
    for cell in central crm files messenger feed ai; do \
        cd "/opt/flexcrm/apps/${cell}"; \
        composer install --prefer-dist --no-interaction; \
        mkdir -p "/var/lib/flexcrm/storage/${cell}/framework/cache" \
                 "/var/lib/flexcrm/storage/${cell}/framework/sessions" \
                 "/var/lib/flexcrm/storage/${cell}/framework/views" \
                 "/var/lib/flexcrm/storage/${cell}/logs"; \
        rm -rf "/opt/flexcrm/apps/${cell}/storage"; \
        ln -s "/var/lib/flexcrm/storage/${cell}" "/opt/flexcrm/apps/${cell}/storage"; \
    done; \
    APP_ENV=local \
    APP_KEY=base64:7rDzsQRzxvxjBCEPYrme5/m14agvYNlUwXuXPVpKaYQ= \
    DB_USERNAME=crm_core_runtime \
    php /opt/flexcrm/apps/crm/artisan modules:compile; \
    mkdir -p /var/lib/flexcrm/storage/internal_files; \
    chown -R 10001:10001 /opt/flexcrm /var/lib/flexcrm /var/cache/opcache

FROM dev-base AS dev-central
ENV FLEXCRM_CELL=central
RUN rm -rf /app && ln -s /opt/flexcrm/apps/central /app
WORKDIR /app
USER 10001:10001
CMD ["/usr/local/bin/flexcrm-http-entrypoint"]

FROM dev-base AS dev-crm
ENV FLEXCRM_CELL=crm
RUN rm -rf /app && ln -s /opt/flexcrm/apps/crm /app
WORKDIR /app
USER 10001:10001
CMD ["/usr/local/bin/flexcrm-http-entrypoint"]

FROM dev-base AS dev-files
ENV FLEXCRM_CELL=files
RUN rm -rf /app && ln -s /opt/flexcrm/apps/files /app
WORKDIR /app
USER 10001:10001
CMD ["/usr/local/bin/flexcrm-http-entrypoint"]

FROM dev-base AS dev-messenger
ENV FLEXCRM_CELL=messenger
RUN rm -rf /app && ln -s /opt/flexcrm/apps/messenger /app
WORKDIR /app
USER 10001:10001
CMD ["/usr/local/bin/flexcrm-http-entrypoint"]

FROM dev-base AS dev-feed
ENV FLEXCRM_CELL=feed
RUN rm -rf /app && ln -s /opt/flexcrm/apps/feed /app
WORKDIR /app
USER 10001:10001
CMD ["/usr/local/bin/flexcrm-http-entrypoint"]

FROM dev-base AS dev-ai
ENV FLEXCRM_CELL=ai
RUN rm -rf /app && ln -s /opt/flexcrm/apps/ai /app
WORKDIR /app
USER 10001:10001
CMD ["/usr/local/bin/flexcrm-http-entrypoint"]
