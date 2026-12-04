# syntax=docker/dockerfile:1.7
# E11.2 Qualification-Only Overlay Dockerfile (ADR-N36, CF-20).
# Inherits EXACTLY from the candidate production cell-slim image (pinned by digest when provided)
# and mounts ONLY the qualification route `/__qual/fpm-probe` via PoisonQualificationController.php.
# This overlay NEVER enters production cell-slim or cell-files-heavy images.

ARG CELL_SLIM_IMAGE=flexcrm/crm-slim:latest
FROM ${CELL_SLIM_IMAGE} AS fpm-qualification

USER root

RUN mkdir -p /opt/flexcrm/qualification /tmp/qual-state \
    && chown -R 10001:10001 /opt/flexcrm/qualification /tmp/qual-state

COPY --chown=10001:10001 docker/qualification/PoisonQualificationController.php /opt/flexcrm/qualification/PoisonQualificationController.php

RUN printf '%s\n' \
    '<?php' \
    'declare(strict_types=1);' \
    'require_once "/app/vendor/autoload.php";' \
    'require_once "/opt/flexcrm/qualification/PoisonQualificationController.php";' \
    'FlexCrm\Qualification\PoisonQualificationController::handleFromGlobals();' \
    > /opt/flexcrm/qualification/fpm-probe.php \
    && chown 10001:10001 /opt/flexcrm/qualification/fpm-probe.php

# Add qualification-only FastCGI location `/__qual/fpm-probe` to Nginx inside the qualification overlay ONLY.
RUN php -r ' \
    $confPath = "/etc/nginx/conf.d/default.conf"; \
    $raw = (string) file_get_contents($confPath); \
    $loc = "\n    location = /__qual/fpm-probe {\n" \
        . "        include fastcgi_params;\n" \
        . "        fastcgi_pass unix:/run/php-fpm/www.sock;\n" \
        . "        fastcgi_param SCRIPT_FILENAME /opt/flexcrm/qualification/fpm-probe.php;\n" \
        . "        fastcgi_param DOCUMENT_ROOT /opt/flexcrm/qualification;\n" \
        . "        fastcgi_param HTTP_PROXY \"\";\n" \
        . "        fastcgi_buffering off;\n" \
        . "        fastcgi_read_timeout 30s;\n" \
        . "    }\n\n    location / {"; \
    $updated = preg_replace("/\\n\\s*location \\/ \\{/", $loc, $raw, 1); \
    if (!is_string($updated) || !str_contains($updated, "location = /__qual/fpm-probe")) { \
        fwrite(STDERR, "Failed to inject qualification Nginx location.\n"); \
        exit(1); \
    } \
    file_put_contents($confPath, $updated); \
'

ENV QUAL_STATE_DIR=/tmp/qual-state \
    FPM_MAX_CHILDREN=1 \
    FPM_START_SERVERS=1 \
    FPM_MIN_SPARE_SERVERS=1 \
    FPM_MAX_SPARE_SERVERS=1

USER 10001:10001
STOPSIGNAL SIGQUIT
CMD ["/usr/local/bin/flexcrm-http-entrypoint"]
