# syntax=docker/dockerfile:1.7
# FlexCRM Multi-Stage Hardened PHP 8.6 + Nginx + Worker + Embedded Renderer Dockerfile (S10, FM-22)

ARG PHP_VERSION=8.6-fpm-bookworm
ARG CLAMAV_BASE_IMAGE=clamav/clamav-debian:1.5.5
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

ARG CELL=crm
ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MIRROR_PATH_REPOS=1 \
    COMPOSER_NO_INTERACTION=1

WORKDIR /opt/flexcrm
COPY packages/ ./packages/
COPY contracts/ ./contracts/
COPY architecture/ ./architecture/
COPY tools/db-verify/src/ ./tools/db-verify/src/
COPY modules/ ./modules/
COPY .private-vendor/ ./.private-vendor/
COPY apps/ ./apps/

RUN case "${CELL}" in \
      central|crm|files|messenger|feed|ai) ;; \
      *) echo "Invalid CELL=${CELL}" >&2; exit 1 ;; \
    esac \
    && find /opt/flexcrm/apps -mindepth 1 -maxdepth 1 -type d ! -name "${CELL}" -exec rm -rf {} + \
    && case "${CELL}" in \
         crm) find modules -mindepth 1 -maxdepth 1 -type d ! -name crm ! -name verticals -exec rm -rf {} + ;; \
         messenger) find modules -mindepth 1 -maxdepth 1 -type d ! -name messenger ! -name notifications -exec rm -rf {} + ;; \
         feed) find modules -mindepth 1 -maxdepth 1 -type d ! -name feed ! -name audit -exec rm -rf {} + ;; \
         *) find modules -mindepth 1 -maxdepth 1 -type d ! -name "${CELL}" -exec rm -rf {} + ;; \
       esac \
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
ARG CELL=crm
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
ARG CELL=crm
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

# Keep Docker's default seccomp policy on the worker and add a stricter filter to
# the renderer and its descendants. Closing inherited descriptors also blocks
# reusable worker connections. The filter is installed before the renderer exec.
FROM php-base AS renderer-sandbox
RUN <<'BUILD'
set -eu
mkdir -p /usr/local/libexec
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

    // Only the native ABI is supported. On x86 also reject the x32 syscall range.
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
rm /tmp/render-offline.c
BUILD

# ── 6. Files Embedded Renderer Worker / cell-files-heavy (Node >= 26.13.1 + libatomic1 + Typst + LO >= 26.2.7) ─
FROM php-base AS files-worker
ARG NODE_VERSION=26.13.1
ARG NODE_SHA256_AMD64=5c063e46bab0fbc1c17cc445d7ff129cbdcd0471be6ed83b6ab864f8143bc864
ARG NODE_SHA256_ARM64=89e1853138db51e8b82d3e98ba9c0d3f2956a28e5e55ea1b7e12d25aae92d5dd
ARG TYPST_VERSION=0.13.1
ARG TYPST_SHA256_AMD64=7d214bfeffc2e585dc422d1a09d2b144969421281e8c7f5d784b65fc69b5673f
ARG TYPST_SHA256_ARM64=4f5b7ee6e57fb639019ee0f6bffcf940edad228ede6ff5269a9f05a1544ceed4
ARG LIBREOFFICE_VERSION=26.2.7.2
ARG LIBREOFFICE_SHA256_AMD64=f57b3451b77f7b417ee654346acd77478800f2ea9685ea9ee4d1f15476f12958
ARG LIBREOFFICE_SHA256_ARM64=0d0791e902e7d87f59b0461944b8b949569027f26137b68493d2be08b614e89c
ENV FLEXCRM_CELL=files \
    FLEXCRM_PHP_MEMORY_LIMIT=256M \
    FLEXCRM_MAX_CONCURRENT_RENDERERS=2

COPY --from=renderer-sandbox /usr/local/libexec/flexcrm-render-offline /usr/local/libexec/

# Node.js >= 26.13.1 + libatomic1 (FM-22) + bubblewrap + pinned LibreOffice 26.2.7 + Typst 0.13.1 (SHA-256 verified)
RUN apt-get update && apt-get install -y --no-install-recommends \
        bubblewrap \
        libatomic1 \
        fonts-dejavu-core \
        fonts-liberation \
        xz-utils \
    && ARCH="$(dpkg --print-architecture)" \
    && case "$ARCH" in \
         amd64) LO_ARCH=x86_64; LO_PLATFORM=x86-64; LO_SHA256="${LIBREOFFICE_SHA256_AMD64}"; TYPST_ARCH=x86_64-unknown-linux-musl; TYPST_SHA256="${TYPST_SHA256_AMD64}"; NODE_ARCH=x64; NODE_SHA256="${NODE_SHA256_AMD64}" ;; \
         arm64) LO_ARCH=aarch64; LO_PLATFORM=aarch64; LO_SHA256="${LIBREOFFICE_SHA256_ARM64}"; TYPST_ARCH=aarch64-unknown-linux-musl; TYPST_SHA256="${TYPST_SHA256_ARM64}"; NODE_ARCH=arm64; NODE_SHA256="${NODE_SHA256_ARM64}" ;; \
         *) exit 1 ;; \
       esac \
    && printf '%s' "$LO_SHA256" | grep -Eq '^[0-9a-f]{64}$' \
    && printf '%s' "$NODE_SHA256" | grep -Eq '^[0-9a-f]{64}$' \
    && printf '%s' "$TYPST_SHA256" | grep -Eq '^[0-9a-f]{64}$' \
    && LO_TAR="LibreOffice_${LIBREOFFICE_VERSION}_Linux_${LO_PLATFORM}_deb.tar.gz" \
    && LO_URL="https://downloadarchive.documentfoundation.org/libreoffice/old/${LIBREOFFICE_VERSION}/deb/${LO_ARCH}/${LO_TAR}" \
    && curl -fsSL --retry 3 "$LO_URL" -o /tmp/libreoffice.tar.gz \
    && printf '%s  /tmp/libreoffice.tar.gz\n' "$LO_SHA256" | sha256sum --check --strict \
    && mkdir /tmp/libreoffice \
    && tar -xzf /tmp/libreoffice.tar.gz --strip-components=1 -C /tmp/libreoffice \
    && apt-get install -y --no-install-recommends /tmp/libreoffice/DEBS/*.deb \
    && ln -s /opt/libreoffice*/program/soffice /usr/local/libexec/libreoffice \
    && INSTALLED_LO="$(/usr/local/libexec/libreoffice --version | awk '/^LibreOffice / {print $2}')" \
    && test -n "$INSTALLED_LO" && dpkg --compare-versions "$INSTALLED_LO" ge 26.2.7 \
    && rm -rf /tmp/libreoffice /tmp/libreoffice.tar.gz \
    && curl -fsSL --retry 3 "https://nodejs.org/dist/v${NODE_VERSION}/node-v${NODE_VERSION}-linux-${NODE_ARCH}.tar.xz" -o /tmp/node.tar.xz \
    && printf '%s  /tmp/node.tar.xz\n' "$NODE_SHA256" | sha256sum --check --strict \
    && tar -xJf /tmp/node.tar.xz -C /usr/local --strip-components=1 \
    && rm -f /tmp/node.tar.xz \
    && node -e "const v=process.versions.node.split('.').map(Number); if(v[0]<26||(v[0]===26&&v[1]<13)||(v[0]===26&&v[1]===13&&v[2]<1)) process.exit(1);" \
    && TYPST_TAR="typst-${TYPST_ARCH}.tar.xz" \
    && TYPST_URL="https://github.com/typst/typst/releases/download/v${TYPST_VERSION}/${TYPST_TAR}" \
    && curl -fsSL --retry 3 "$TYPST_URL" -o /tmp/typst.tar.xz \
    && printf '%s  /tmp/typst.tar.xz\n' "$TYPST_SHA256" | sha256sum --check --strict \
    && tar -xJf /tmp/typst.tar.xz -C /tmp \
    && install -m 0755 "/tmp/typst-${TYPST_ARCH}/typst" /usr/local/bin/typst \
    && rm -rf /tmp/typst* /var/lib/apt/lists/*

# Install locked settings into the registry of the upstream LibreOffice build.
RUN <<'BUILD'
set -eu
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
profile="$(mktemp -d /tmp/lo-profile-XXXXXX)"
trap 'rm -rf -- "$profile"' EXIT
env -i HOME="$profile" TMPDIR="$profile" PATH=/usr/local/bin:/usr/bin:/bin LANG=C.UTF-8 \
    timeout --kill-after=5s 55s /usr/local/libexec/flexcrm-render-offline \
    /usr/local/libexec/libreoffice --headless --norestore --nolockcheck --nodefault \
    "-env:UserInstallation=file://$profile" "$@"
SH
chmod 0755 /usr/local/bin/flexcrm-soffice
BUILD

COPY --from=cell-builder --chown=10001:10001 /opt/flexcrm /opt/flexcrm
COPY --from=cell-builder --chown=10001:10001 /var/cache/opcache /var/cache/opcache
RUN test -d /opt/flexcrm/apps/files \
    && cd /opt/flexcrm/.private-vendor/vaulter-editor-pro \
    && npm ci --ignore-scripts --workspace @vaulter/editor-pro-docx --include-workspace-root=false \
    && npm run build --workspace @vaulter/editor-pro-docx \
    && npm prune --omit=dev --ignore-scripts --workspace @vaulter/editor-pro-docx --include-workspace-root=false \
    && chown -R 10001:10001 /opt/flexcrm/.private-vendor/vaulter-editor-pro \
    && ln -s /opt/flexcrm/apps/files /app

WORKDIR /app
USER 10001:10001
STOPSIGNAL SIGTERM
ENTRYPOINT ["php", "/app/artisan"]
CMD ["queue:work", "--tries=3"]

# ── 7. Laravel Reverb WebSocket Broker Target (PHP 8.6 + ext-uv, :8081) ──────────────
FROM php-base AS reverb
ENV FLEXCRM_CELL=messenger \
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
RUN test -d /opt/flexcrm/apps/messenger \
    && ln -s /opt/flexcrm/apps/messenger /app

RUN <<'BUILD'
set -eu
cat >/usr/local/bin/flexcrm-reverb <<'SH'
#!/bin/sh
set -eu
REVERB_APP_SECRET="$(cat "${REVERB_APP_SECRET_FILE:?Missing Reverb secret file}")"
: "${REVERB_APP_SECRET:?Empty Reverb secret file}"
export REVERB_APP_SECRET
exec php /app/artisan "$@"
SH
chmod 0755 /usr/local/bin/flexcrm-reverb
BUILD

WORKDIR /app
USER 10001:10001
EXPOSE 8081
STOPSIGNAL SIGTERM
ENTRYPOINT ["/usr/local/bin/flexcrm-reverb"]
CMD ["reverb:start", "--host=0.0.0.0", "--port=8081"]

# ── 8. ClamAV with immutable daemon configuration and persisted data ────────────────
FROM ${CLAMAV_BASE_IMAGE} AS clamav
USER root
COPY --chmod=0755 docker/clamav/entrypoint.sh /usr/local/bin/flexcrm-clamav
RUN <<'BUILD'
set -eu
sed -i -E '/^(DatabaseDirectory|TemporaryDirectory|LocalSocket|TCPAddr|TCPSocket|User|PidFile|LogFile)[[:space:]]/d' /etc/clamav/clamd.conf
cat >>/etc/clamav/clamd.conf <<'CONF'

DatabaseDirectory /var/lib/clamav-data
TemporaryDirectory /tmp/scans
LocalSocket /tmp/scans/clamd.sock
TCPSocket 3310
CONF
sed -i -E '/^(DatabaseDirectory|DatabaseOwner|NotifyClamd|PidFile|UpdateLogFile)[[:space:]]/d' /etc/clamav/freshclam.conf
cat >>/etc/clamav/freshclam.conf <<'CONF'

DatabaseDirectory /var/lib/clamav-data
NotifyClamd /etc/clamav/clamd.conf
CONF
test -n "$(find /etc/clamav/certs -type f -print -quit)"
BUILD
USER 10001:10001
ENTRYPOINT ["/usr/local/bin/flexcrm-clamav"]
CMD []
