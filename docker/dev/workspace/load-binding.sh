#!/bin/sh
# Sourced by the three local HTTP processes pinned to the bootstrapped tenant.
[ "$APP_ENV" = local ] || exit 1
IFS='|' read -r db account incarnation generation < /run/secrets/shared/tenant-binding || exit 1
if [ "${DB_DATABASE:-$db}" != "$db" ] || [ "${CELL_ACCOUNT_ID:-$account}" != "$account" ] ||
   [ "${CELL_TENANT_INCARNATION:-$incarnation}" != "$incarnation" ] ||
   [ "${CELL_TENANT_RESOURCE_REF:-account:$account}" != "account:$account" ] ||
   [ "${CELL_TENANT_RECOVERY_GENERATION:-$generation}" != "$generation" ]; then
    echo "Local tenant overrides disagree with the verified database binding" >&2
    exit 1
fi
export DB_DATABASE="$db" CELL_ACCOUNT_ID="$account" CELL_TENANT_INCARNATION="$incarnation"
export CELL_TENANT_RESOURCE_REF="account:$account" CELL_TENANT_RECOVERY_GENERATION="$generation"
unset db account incarnation generation
