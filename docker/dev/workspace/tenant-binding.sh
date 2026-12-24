#!/usr/bin/env bash
# Read the provisioned route and fail before starting a service against a different clone.
set -euo pipefail
[[ "$APP_ENV" == local ]]
export PGPASSWORD="${DB_ADMIN_PASSWORD:-${POSTGRES_PASSWORD:-${DB_PASSWORD:?}}}"
query=(psql -X -At -v ON_ERROR_STOP=1 -h "$DB_HOST" -p "$DB_PORT" -U "${DB_ADMIN_USER:-postgres}")
route=$("${query[@]}" -d "${DB_DATABASE:-flexcrm_control}" -v slug="$FLEXCRM_SEED_ACCOUNT_SLUG" <<'SQL'
SELECT r.database_name, a.id, r.incarnation, r.recovery_generation
FROM provisioning.cp_accounts a JOIN provisioning.cp_control_routes r ON r.account_id = a.id
WHERE a.slug = lower(:'slug') AND a.status = 'active' AND a.deleted_at IS NULL AND r.route_state = 'active'
  AND r.database_name = 'acc_' || replace(a.id::text, '-', '');
SQL
)
db=${route%%|*}
[[ "$db" =~ ^acc_[0-9a-f]{32}$ ]] || { echo "Invalid local database name" >&2; exit 1; }
binding=$("${query[@]}" -d "$db" <<'SQL'
SELECT current_database(), account_id, incarnation, recovery_generation FROM public.tenant_binding
WHERE singleton AND protocol='tenant.binding/1' AND owner_id='tenant-postgres'
  AND resource_ref='account:' || account_id::text AND plane_kind='tenant_data'
  AND incarnation ~ '^[0-9a-f-]{36}$' AND recovery_generation ~ '^[0-9a-f]{32}$';
SQL
)
[[ "$route" == "$binding" ]] || { echo "Local tenant and control route disagree" >&2; exit 1; }
file=/run/secrets/shared/tenant-binding
printf '%s\n' "$binding" > "$file.tmp"
chmod 644 "$file.tmp"
mv "$file.tmp" "$file"
printf '%s\n' "$db"
