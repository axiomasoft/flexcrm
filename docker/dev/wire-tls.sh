#!/bin/sh
# Local service certificates. Only the bootstrap container can see all four private volumes.
set -eu
[ "${APP_ENV:-}" = local ] || exit 1
umask 077
mkdir -p /run/secrets/shared
bundle=/run/secrets/shared/dev-wire-ca.pem
cat /etc/ssl/certs/ca-certificates.crt > "$bundle.tmp"
for cell in crm files messenger feed; do
    dir=/wire-tls/$cell
    if ! openssl x509 -in "$dir/server.crt" -noout -checkend 86400 >/dev/null 2>&1 || [ ! -s "$dir/server.key" ]; then
        openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -noenc \
            -keyout "$dir/server.key" -out "$dir/server.crt" -days 365 \
            -subj "/CN=$cell-http" -addext "subjectAltName=DNS:$cell-http" \
            -addext "basicConstraints=critical,CA:FALSE" -addext "extendedKeyUsage=serverAuth"
    fi
    chown 10001:10001 "$dir/server.key" "$dir/server.crt"
    cat "$dir/server.crt" >> "$bundle.tmp"
done
chmod 644 "$bundle.tmp"
mv "$bundle.tmp" "$bundle"
