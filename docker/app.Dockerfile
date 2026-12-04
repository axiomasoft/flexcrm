# syntax=docker/dockerfile:1.7
# FlexCRM 7-Stage Verified Multi-Stage Production Dockerfile (S10, S16, ADR-N36, E11.1)
# Stages:
#   1. base-php
#   2. artifact-fetcher
#   3. frontend-builder
#   4. composer-prod
#   5. cell-slim
#   6. cell-files-heavy
#   7. dev-tools (NEVER referenced in compose.prod.yaml)

# ── 1. base-php (PHP 8.6-fpm-bookworm pinned by OCI digest, zero build deps in final layer) ──
FROM php@sha256:ca011d23187931fef48cac15c66a298cf16ee0bc3b83830ccaa5f0daa699dab3 AS base-php
LABEL org.opencontainers.image.base.name="php:8.6-fpm-bookworm"

RUN set -eu; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        ca-certificates \
        libfreetype6 \
        libicu72 \
        libjpeg62-turbo \
        libpng16-16 \
        libpq5 \
        libsodium23 \
        libuv1 \
        libwebp7 \
        libxml2 \
        libzip4 \
        nginx \
        zlib1g; \
    build_deps="$PHPIZE_DEPS libfreetype6-dev libicu-dev libjpeg62-turbo-dev libpng-dev libpq-dev libsodium-dev libuv1-dev libwebp-dev libxml2-dev libzip-dev pkg-config zlib1g-dev"; \
    apt-get install -y --no-install-recommends $build_deps; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" \
        bcmath \
        exif \
        gd \
        intl \
        opcache \
        pcntl \
        pdo_pgsql \
        pgsql \
        sockets \
        zip; \
    pecl install redis; \
    pecl install uv; \
    docker-php-ext-enable redis uv; \
    php -r 'foreach (["pdo_pgsql","pgsql","bcmath","sodium","zip","xmlreader","libxml","mbstring","zlib","intl","gd","exif","sockets","pcntl","Zend OPcache","redis","uv"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "Missing PHP extension: $e\n"); exit(1); } }'; \
    apt-get purge -y --auto-remove $build_deps; \
    rm -rf /var/lib/apt/lists/* /tmp/pear

RUN groupadd --gid 10001 appuser \
    && useradd --uid 10001 --gid 10001 --create-home --shell /usr/sbin/nologin appuser \
    && mkdir -p /var/cache/opcache /var/lib/flexcrm/storage /run/php-fpm /run/nginx /tmp/nginx /var/cache/nginx /run/secrets /var/run/flexcrm-progress \
    && chown -R 10001:10001 /var/cache/opcache /var/lib/flexcrm /run/php-fpm /run/nginx /tmp/nginx /var/cache/nginx /var/log/nginx /var/run/flexcrm-progress

COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY docker/php/runtime.ini /usr/local/etc/php/conf.d/runtime.ini
COPY docker/php/fpm-pool.conf.tmpl /usr/local/etc/php-fpm.d/www.conf.tmpl
COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY docker/scripts/init-storage.php /usr/local/bin/init-storage.php

RUN set -eu; \
    chmod 0755 /usr/local/bin/init-storage.php; \
    printf '%s\n' \
        '[global]' \
        'pid = /run/php-fpm/php-fpm.pid' \
        'error_log = /proc/self/fd/2' \
        'daemonize = no' \
        'process_control_timeout = 25s' \
        'include=/run/php-fpm/*.conf' \
        > /usr/local/etc/php-fpm.conf; \
    rm -f /usr/local/etc/php-fpm.d/www.conf.default /usr/local/etc/php-fpm.d/zz-docker.conf; \
    php -r '
        $tmpl = (string) file_get_contents("/usr/local/etc/php-fpm.d/www.conf.tmpl");
        $rendered = preg_replace_callback(
            "/\\$\\{([A-Za-z_][A-Za-z0-9_]*)(?::-([^}]*))?\\}/",
            static function (array $m): string {
                $val = getenv($m[1]);
                return ($val !== false && $val !== "") ? $val : ($m[2] ?? "");
            },
            $tmpl
        );
        if (!is_string($rendered) || preg_match("/\\$\\{[A-Za-z_]/", $rendered) === 1) {
            fwrite(STDERR, "Unexpanded variable in php-fpm pool config\n");
            exit(1);
        }
        file_put_contents("/run/php-fpm/www.conf", $rendered);
    '; \
    cp /run/php-fpm/www.conf /usr/local/etc/php-fpm.d/www.conf; \
    php-fpm -tt; \
    rm -f /run/php-fpm/www.conf

RUN <<'ENTRYPOINT'
set -eu
cat >/usr/local/bin/flexcrm-http-entrypoint <<'SH'
#!/usr/bin/env bash
set -euo pipefail
mkdir -p /run/php-fpm /run/nginx /tmp/nginx/client_body /tmp/nginx/proxy /tmp/nginx/fastcgi /tmp/nginx/uwsgi /tmp/nginx/scgi
export FPM_MAX_CHILDREN="${FPM_MAX_CHILDREN:-${FLEXCRM_FPM_MAX_CHILDREN:-16}}"
export FPM_START_SERVERS="${FPM_START_SERVERS:-4}"
export FPM_MIN_SPARE_SERVERS="${FPM_MIN_SPARE_SERVERS:-2}"
export FPM_MAX_SPARE_SERVERS="${FPM_MAX_SPARE_SERVERS:-8}"
export FPM_EFFECTIVE_MAX_REQUESTS="${FPM_EFFECTIVE_MAX_REQUESTS:-1}"
php -r '
    $tmpl = (string) file_get_contents("/usr/local/etc/php-fpm.d/www.conf.tmpl");
    $rendered = preg_replace_callback(
        "/\\$\\{([A-Za-z_][A-Za-z0-9_]*)(?::-([^}]*))?\\}/",
        static function (array $m): string {
            $val = getenv($m[1]);
            return ($val !== false && $val !== "") ? $val : ($m[2] ?? "");
        },
        $tmpl
    );
    if (!is_string($rendered) || preg_match("/\\$\\{[A-Za-z_]/", $rendered) === 1) {
        fwrite(STDERR, "Unexpanded variable in php-fpm pool config\n");
        exit(1);
    }
    file_put_contents("/run/php-fpm/www.conf", $rendered);
'
php-fpm -tt
php-fpm -F &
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
chmod 0755 /usr/local/bin/flexcrm-http-entrypoint
cat >/usr/local/bin/flexcrm-reverb <<'SH'
#!/usr/bin/env sh
set -eu
REVERB_APP_SECRET="$(cat "${REVERB_APP_SECRET_FILE:?Missing Reverb secret file}")"
: "${REVERB_APP_SECRET:?Empty Reverb secret file}"
export REVERB_APP_SECRET
exec php /app/artisan "$@"
SH
chmod 0755 /usr/local/bin/flexcrm-reverb
ENTRYPOINT

# ── 2. artifact-fetcher (SHA-256 verified against docker/artifacts.lock BEFORE unpack) ─
FROM php@sha256:ca011d23187931fef48cac15c66a298cf16ee0bc3b83830ccaa5f0daa699dab3 AS artifact-fetcher
ARG TARGETARCH

RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        jq \
        xz-utils \
    && rm -rf /var/lib/apt/lists/*

COPY docker/artifacts.lock /build/docker/artifacts.lock
COPY --chmod=0755 docker/scripts/fetch-verified-artifact.sh /build/docker/scripts/fetch-verified-artifact.sh

RUN set -eu; \
    case "${TARGETARCH}" in \
        amd64) LOCK_ARCH="linux/amd64" ;; \
        arm64) LOCK_ARCH="linux/arm64" ;; \
        *) echo "Unsupported TARGETARCH=${TARGETARCH}" >&2; exit 1 ;; \
    esac; \
    mkdir -p /out/libreoffice-debs /out/node /tmp/fetch; \
    /build/docker/scripts/fetch-verified-artifact.sh composer "$LOCK_ARCH" /tmp/fetch/composer.phar; \
    chmod 0755 /tmp/fetch/composer.phar; \
    mv /tmp/fetch/composer.phar /out/composer; \
    /build/docker/scripts/fetch-verified-artifact.sh typst "$LOCK_ARCH" /tmp/fetch/typst.tar.xz; \
    tar -xJf /tmp/fetch/typst.tar.xz -C /tmp/fetch; \
    find /tmp/fetch -maxdepth 2 -type f -name typst -exec install -m 0755 {} /out/typst \;; \
    test -x /out/typst; \
    /build/docker/scripts/fetch-verified-artifact.sh libreoffice "$LOCK_ARCH" /tmp/fetch/libreoffice.tar.gz; \
    tar -xzf /tmp/fetch/libreoffice.tar.gz --strip-components=1 -C /tmp/fetch; \
    cp /tmp/fetch/DEBS/*.deb /out/libreoffice-debs/; \
    /build/docker/scripts/fetch-verified-artifact.sh node "$LOCK_ARCH" /tmp/fetch/node.tar.xz; \
    tar -xJf /tmp/fetch/node.tar.xz -C /out/node --strip-components=1; \
    rm -rf /tmp/fetch

# ── 3. frontend-builder (Node build-time only; exports compiled static assets) ────────
FROM node@sha256:0042e17d232a87a2cd485be1da7900fca4d10a4ad11b29e9285da1d2e54798c9 AS frontend-builder
ARG CELL=crm
WORKDIR /build
COPY apps/ ./apps/
RUN set -eu; \
    mkdir -p /out/public; \
    if [ -d "/build/apps/${CELL}/public" ]; then \
        cp -a "/build/apps/${CELL}/public/." /out/public/; \
    fi; \
    if [ -f "/build/apps/${CELL}/package.json" ] && [ -f "/build/apps/${CELL}/package-lock.json" ]; then \
        cd "/build/apps/${CELL}"; \
        npm ci --ignore-scripts --no-audit --no-fund; \
        npm run build; \
        if [ -d "/build/apps/${CELL}/public/build" ]; then \
            mkdir -p /out/public/build; \
            cp -a "/build/apps/${CELL}/public/build/." /out/public/build/; \
        fi; \
    fi

# ── 4. composer-prod (Positive module list from architecture/manifests/modules.json) ─
FROM base-php AS composer-prod
ARG CELL=crm
ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MIRROR_PATH_REPOS=1 \
    COMPOSER_NO_INTERACTION=1

COPY --from=artifact-fetcher /out/composer /usr/local/bin/composer

WORKDIR /opt/flexcrm
COPY packages/ ./packages/
COPY contracts/ ./contracts/
COPY architecture/ ./architecture/
COPY tools/db-verify/src/ ./tools/db-verify/src/
COPY modules/ ./modules/
COPY .private-vendor/ ./.private-vendor/
COPY apps/ ./apps/

RUN --mount=type=secret,id=composer_auth,target=/root/.composer/auth.json,required=false \
    set -eu; \
    case "${CELL}" in \
        central|crm|files|messenger|feed|ai) ;; \
        *) echo "Invalid CELL=${CELL}" >&2; exit 1 ;; \
    esac; \
    find /opt/flexcrm/apps -mindepth 1 -maxdepth 1 -type d ! -name "${CELL}" -exec rm -rf {} +; \
    php -r ' \
        $cell = $argv[1]; \
        $manifest = json_decode(file_get_contents("/opt/flexcrm/architecture/manifests/modules.json"), true, 512, JSON_THROW_ON_ERROR); \
        $allowed = []; \
        foreach ($manifest["modules"] ?? [] as $m) { \
            if (($m["cell"] ?? null) === $cell && is_string($m["path"] ?? null)) { \
                $allowed[] = "/opt/flexcrm/" . trim($m["path"], "/"); \
            } \
        } \
        if ($allowed === []) { fwrite(STDERR, "No modules found for cell $cell\n"); exit(1); } \
        $keepParents = array_unique(array_map("dirname", $allowed)); \
        foreach (glob("/opt/flexcrm/modules/*", GLOB_ONLYDIR) ?: [] as $groupDir) { \
            if (!in_array($groupDir, $keepParents, true)) { \
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($groupDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); \
                foreach ($it as $item) { $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()); } \
                rmdir($groupDir); \
                continue; \
            } \
            foreach (glob($groupDir . "/*", GLOB_ONLYDIR) ?: [] as $modDir) { \
                if (!in_array($modDir, $allowed, true)) { \
                    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($modDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); \
                    foreach ($it as $item) { $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()); } \
                    rmdir($modDir); \
                } \
            } \
        } \
    ' "${CELL}"; \
    cd "/opt/flexcrm/apps/${CELL}"; \
    composer install --no-dev --prefer-dist --classmap-authoritative --no-interaction; \
    php -d opcache.file_cache_read_only=0 -r ' \
        $dirs = ["/opt/flexcrm/apps/'"${CELL}"'/vendor", "/opt/flexcrm/packages", "/opt/flexcrm/modules"]; \
        foreach ($dirs as $dir) { \
            if (!is_dir($dir)) continue; \
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir)); \
            foreach ($it as $f) { \
                if ($f->isFile() && $f->getExtension() === "php") { @opcache_compile_file($f->getPathname()); } \
            } \
        } \
    '; \
    rm -rf "/opt/flexcrm/apps/${CELL}/storage"; \
    ln -s /var/lib/flexcrm/storage "/opt/flexcrm/apps/${CELL}/storage"; \
    chown -R 10001:10001 /opt/flexcrm /var/cache/opcache

# ── 5. cell-slim (HTTP / Worker / Scheduler / Reverb slim runtime — zero Node/Composer/dev-tools/LO/Typst) ─
FROM base-php AS cell-slim
ARG CELL=crm
ENV FLEXCRM_CELL=${CELL} \
    FLEXCRM_PHP_MEMORY_LIMIT=160M \
    FLEXCRM_FPM_MAX_CHILDREN=8

COPY --from=composer-prod --chown=10001:10001 /opt/flexcrm /opt/flexcrm
COPY --from=composer-prod --chown=10001:10001 /var/cache/opcache /var/cache/opcache
COPY --from=frontend-builder --chown=10001:10001 /out/public /opt/flexcrm/apps/${CELL}/public

RUN set -eu; \
    ln -s "/opt/flexcrm/apps/${CELL}" /app; \
    ! command -v node; \
    ! command -v composer; \
    ! command -v phpunit; \
    ! command -v phpstan; \
    ! command -v deptrac; \
    ! command -v libreoffice; \
    ! command -v soffice; \
    ! command -v typst

WORKDIR /app
USER 10001:10001
EXPOSE 8080
STOPSIGNAL SIGQUIT
CMD ["/usr/local/bin/flexcrm-http-entrypoint"]

# ── 6. cell-files-heavy (files-worker-heavy ONLY: single verified LO 26.2.7 + Typst 0.13.1 + Node 26.13.1) ─
FROM cell-slim AS cell-files-heavy
USER root
ENV FLEXCRM_PHP_MEMORY_LIMIT=256M \
    FLEXCRM_MAX_CONCURRENT_RENDERERS=2

COPY --from=artifact-fetcher /out/libreoffice-debs /tmp/lo-debs
COPY --from=artifact-fetcher /out/typst /usr/local/bin/typst
COPY --from=artifact-fetcher /out/node /usr/local

RUN <<'BUILD'
set -eu
test "${FLEXCRM_CELL}" = "files"
apt-get update
apt-get install -y --no-install-recommends \
    bubblewrap \
    fonts-dejavu-core \
    fonts-liberation \
    gcc \
    libc6-dev \
    libatomic1 \
    xz-utils
apt-get install -y --no-install-recommends /tmp/lo-debs/*.deb
rm -rf /tmp/lo-debs /var/lib/apt/lists/*
mkdir -p /usr/local/libexec
ln -s /opt/libreoffice*/program/soffice /usr/local/libexec/libreoffice
INSTALLED_LO="$(/usr/local/libexec/libreoffice --version | awk '/^LibreOffice / {print $2}')"
test -n "$INSTALLED_LO" && dpkg --compare-versions "$INSTALLED_LO" ge 26.2.7
test "$(dpkg-query -W -f='${Package}\n' 2>/dev/null | grep -c '^libreoffice-' || true)" -eq 0
node -e "const v=process.versions.node.split('.').map(Number); if(v[0]<26||(v[0]===26&&v[1]<13)||(v[0]===26&&v[1]===13&&v[2]<1)) process.exit(1);"

cat >/tmp/render-offline.c <<'C'
#define _GNU_SOURCE
#include <errno.h>
#include <limits.h>
#include <linux/audit.h>
#include <linux/filter.h>
#include <linux/seccomp.h>
#include <stddef.h>
#include <sys/prctl.h>
#include <sys/syscall.h>
#include <stdio.h>
#include <stdlib.h>
#include <sys/stat.h>
#include <unistd.h>

int main(int argc, char **argv)
{
    if (argc < 2) {
        return EXIT_FAILURE;
    }
    for (int fd = 0; fd < 3; fd++) {
        struct stat info;
        if (fstat(fd, &info) == 0 && S_ISSOCK(info.st_mode)) {
            fputs("Refusing inherited socket on standard streams\n", stderr);
            return EXIT_FAILURE;
        }
    }
    if (close_range(3, UINT_MAX, 0) == -1) {
        perror("close_range");
        return EXIT_FAILURE;
    }
#if defined(__x86_64__)
#define NATIVE_ARCH AUDIT_ARCH_X86_64
#elif defined(__aarch64__)
#define NATIVE_ARCH AUDIT_ARCH_AARCH64
#else
#error Unsupported renderer architecture
#endif
#define DENY_SYSCALL(number) \
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, number, 0, 1), \
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ERRNO | EPERM)
    struct sock_filter instructions[] = {
        BPF_STMT(BPF_LD | BPF_W | BPF_ABS, offsetof(struct seccomp_data, arch)),
        BPF_JUMP(BPF_JMP | BPF_JEQ | BPF_K, NATIVE_ARCH, 1, 0),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_KILL_PROCESS),
        BPF_STMT(BPF_LD | BPF_W | BPF_ABS, offsetof(struct seccomp_data, nr)),
#if defined(__x86_64__)
        BPF_JUMP(BPF_JMP | BPF_JGE | BPF_K, 0x40000000, 0, 1),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_KILL_PROCESS),
#endif
        DENY_SYSCALL(SYS_socket),
        DENY_SYSCALL(SYS_io_uring_setup),
        DENY_SYSCALL(SYS_ptrace),
        DENY_SYSCALL(SYS_pidfd_getfd),
        DENY_SYSCALL(SYS_process_vm_readv),
        DENY_SYSCALL(SYS_process_vm_writev),
        BPF_STMT(BPF_RET | BPF_K, SECCOMP_RET_ALLOW),
    };
    struct sock_fprog filter = {
        .len = sizeof(instructions) / sizeof(instructions[0]),
        .filter = instructions,
    };
    if (prctl(PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0) == -1
        || prctl(PR_SET_SECCOMP, SECCOMP_MODE_FILTER, &filter, 0, 0) == -1) {
        perror("Installing renderer seccomp filter");
        return EXIT_FAILURE;
    }
    execv(argv[1], argv + 1);
    perror("execv");
    return EXIT_FAILURE;
}
C
cc -O2 -Wall -Wextra -Werror /tmp/render-offline.c -o /usr/local/libexec/flexcrm-render-offline
rm -f /tmp/render-offline.c
apt-get purge -y --auto-remove gcc libc6-dev
rm -rf /var/lib/apt/lists/*

registry="$(dirname "$(readlink -f /usr/local/libexec/libreoffice)")/../share/registry"
test -d "$registry"
cat >"$registry/flexcrm-hardening.xcd" <<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<oor:data xmlns:oor="http://openoffice.org/2001/registry">
  <oor:component-data oor:name="Common" oor:package="org.openoffice.Office">
    <node oor:name="Security">
      <node oor:name="Scripting">
        <prop oor:name="MacroSecurityLevel" oor:finalized="true"><value>4</value></prop>
        <prop oor:name="BlockUntrustedRefererLinks" oor:finalized="true"><value>true</value></prop>
      </node>
    </node>
  </oor:component-data>
</oor:data>
XML
cat >/usr/local/bin/flexcrm-soffice <<'SH'
#!/bin/sh
set -eu
for arg in "$@"; do
    case "$arg" in
        -env:*|--accept|--accept=*|--unaccept|--unaccept=*) exit 2 ;;
    esac
done
profile="$(mktemp -d /tmp/lo-job-XXXXXX)"
trap 'rm -rf -- "$profile"' EXIT
env -i HOME="$profile" TMPDIR="$profile" PATH=/usr/local/bin:/usr/bin:/bin LANG=C.UTF-8 \
    timeout --kill-after=5s 55s /usr/local/libexec/flexcrm-render-offline \
    /usr/local/libexec/libreoffice --headless --norestore --nolockcheck --nodefault \
    "-env:UserInstallation=file://$profile" "$@"
SH
chmod 0755 /usr/local/bin/flexcrm-soffice
ln -sf /usr/local/bin/flexcrm-soffice /usr/local/bin/soffice
cd /opt/flexcrm/.private-vendor/vaulter-editor-pro
npm ci --ignore-scripts --workspace @vaulter/editor-pro-docx --include-workspace-root=false
npm run build --workspace @vaulter/editor-pro-docx
npm prune --omit=dev --ignore-scripts --workspace @vaulter/editor-pro-docx --include-workspace-root=false
chown -R 10001:10001 /opt/flexcrm/.private-vendor/vaulter-editor-pro
BUILD

WORKDIR /app
USER 10001:10001
STOPSIGNAL SIGTERM
ENTRYPOINT ["php", "/app/artisan"]
CMD ["queue:work", "--tries=3"]

# ── 7. dev-tools (CI / QA tools from tools/composer.lock — FORBIDDEN in compose.prod.yaml) ─
FROM base-php AS dev-tools
ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1

COPY --from=artifact-fetcher /out/composer /usr/local/bin/composer
WORKDIR /opt/flexcrm-tools
COPY tools/composer.json tools/composer.lock ./
RUN composer install --prefer-dist --no-interaction --no-progress
USER 10001:10001
