#!/usr/bin/env bash
set -euo pipefail

sh /usr/local/bin/flexcrm-dev-wire-tls

export FLEXCRM_PHP_MEMORY_LIMIT="${FLEXCRM_PHP_MEMORY_LIMIT:-512M}"
PG_HOST="${DB_HOST:-postgres}"
PG_PORT="${DB_PORT:-5432}"
PG_ADMIN_USER="${DB_ADMIN_USER:-postgres}"
PG_ADMIN_PASS="${POSTGRES_PASSWORD:-${DB_PASSWORD:-FlexCrmPostgres2026!}}"
CONTROL_DB="${DB_DATABASE:-flexcrm_control}"
DEV_DB_PASS="${FLEXCRM_DEV_DB_PASS:-FlexCrmDevDb2026!}"
REDIS_HOST="${REDIS_HOST:-redis}"
REDIS_PORT="${REDIS_PORT:-6379}"

echo "[dev-bootstrap] Waiting for PostgreSQL at ${PG_HOST}:${PG_PORT}..."
until PGPASSWORD="$PG_ADMIN_PASS" pg_isready -h "$PG_HOST" -p "$PG_PORT" -U "$PG_ADMIN_USER" >/dev/null 2>&1; do
  sleep 1
done

echo "[dev-bootstrap] Waiting for Redis at ${REDIS_HOST}:${REDIS_PORT}..."
until php -r "\$r = new Redis(); exit(@\$r->connect(\$argv[1], (int) \$argv[2], 1.5) ? 0 : 1);" "$REDIS_HOST" "$REDIS_PORT"; do
  sleep 1
done

mkdir -p \
  /run/secrets/central/idp-ed25519 \
  /run/secrets/crm/idp-ed25519 \
  /run/secrets/central/tenant-route-ed25519 \
  /run/secrets/central/tariffler-ed25519 \
  /run/secrets/crm/tariffler-ed25519 \
  /run/secrets/central/template-signing \
  /run/secrets/shared

echo "[dev-bootstrap] Ensuring Ed25519 dev keys..."
php <<'PHP'
<?php
declare(strict_types=1);

$ensurePair = static function (string $dir, string $kid, string $mode): array {
    $signPath = $dir.'/'.($mode === 'tariffler' ? 'keys.json' : 'signing.json');
    if (is_file($signPath)) {
        $data = json_decode((string) file_get_contents($signPath), true, flags: JSON_THROW_ON_ERROR);
        $activeKid = $data['active'] ?? $kid;
        $seed = base64_decode((string) ($data['keys'][$activeKid] ?? ''), true);
        if (is_string($seed) && strlen($seed) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            $pair = sodium_crypto_sign_seed_keypair($seed);
            return [$activeKid, sodium_crypto_sign_publickey($pair), sodium_crypto_sign_secretkey($pair)];
        }
    }
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    $pub = sodium_crypto_sign_publickey($pair);
    $seed = substr($secret, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES);

    file_put_contents($signPath, json_encode([
        'active' => $kid,
        'keys' => [$kid => base64_encode($seed)],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

    return [$kid, $pub, $secret];
};

// 1. Central IdP signing & CRM IdP verification
[$idpKid, $idpPub] = $ensurePair('/run/secrets/central/idp-ed25519', 'idp-k1', 'idp');
$idpVerify = json_encode(['keys' => [$idpKid => base64_encode($idpPub)]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
file_put_contents('/run/secrets/central/idp-ed25519/verification.json', $idpVerify);
file_put_contents('/run/secrets/crm/idp-ed25519/verification.json', $idpVerify);

// 2. Tenant route descriptor Ed25519 (base64url no padding for TenantBindingAdapter)
[$routeKid, $routePub] = $ensurePair('/run/secrets/central/tenant-route-ed25519', 'route-k1', 'route');
$routeVerify = json_encode(['keys' => [$routeKid => base64_encode($routePub)]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
file_put_contents('/run/secrets/central/tenant-route-ed25519/verification.json', $routeVerify);
$routePubB64Url = rtrim(strtr(base64_encode($routePub), '+/', '-_'), '=');
$routePublicKeysJson = json_encode([$routeKid => $routePubB64Url], JSON_UNESCAPED_SLASHES);

// 3. Tariffler EntitlementSnapshot v1 Ed25519 (keys.json format)
[$entKid, $entPub] = $ensurePair('/run/secrets/central/tariffler-ed25519', 'entitlements-k1', 'tariffler');
$entPubB64 = base64_encode($entPub);
$crmTarifflerKeys = json_encode([
    'keys' => [
        $entKid => [
            'status' => 'active',
            'public_key' => $entPubB64,
        ],
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
$peers = ['crm', 'files', 'messenger', 'feed'];
foreach ($peers as $cell) {
    $dir = "/run/secrets/$cell/tariffler-ed25519";
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new RuntimeException('Cannot create entitlement verifier directory.');
    }
    if (!file_put_contents("$dir/keys.json", $crmTarifflerKeys)) {
        throw new RuntimeException('Cannot install entitlement verifier.');
    }
}

// Keep existing local issuer keys across restarts. Never reuse the TLS keys.
foreach ($peers as $issuer) {
    $keyFile = "/run/secrets/$issuer/wire/$issuer.json";
    $encoded = is_file($keyFile) ? file_get_contents($keyFile) : json_encode([
        'active' => 'local-v1', 'keys' => ['local-v1' => base64_encode(random_bytes(32))],
    ], JSON_THROW_ON_ERROR);
    $ring = json_decode($encoded, true, flags: JSON_THROW_ON_ERROR);
    if (strlen((string) base64_decode($ring['keys'][$ring['active']] ?? '', true)) < 32) {
        throw new RuntimeException('Invalid local Wire issuer key.');
    }
    foreach ($peers as $peer) {
        if ($peer !== $issuer && $peer !== 'crm' && $issuer !== 'crm') {
            continue;
        }
        $dir = "/run/secrets/$peer/wire";
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            throw new RuntimeException('Cannot create local Wire mount.');
        }
        $target = "$dir/$issuer.json";
        if (!is_file($target)) {
            if (!file_put_contents($target, $encoded) || !chown($target, 10001) || !chmod($target, 0600)) {
                throw new RuntimeException('Cannot install local Wire key.');
            }
        }
    }
}
$entPublicKeysJson = json_encode([$entKid => $entPubB64], JSON_UNESCAPED_SLASHES);

// 4. Golden template signing key (64-byte Ed25519 secret key in base64url)
$tplEnvFile = '/run/secrets/central/template-signing/signing.env';
if (!is_file($tplEnvFile)) {
    $tplPair = sodium_crypto_sign_keypair();
    $tplSecB64Url = rtrim(strtr(base64_encode(sodium_crypto_sign_secretkey($tplPair)), '+/', '-_'), '=');
    $tplPubB64Url = rtrim(strtr(base64_encode(sodium_crypto_sign_publickey($tplPair)), '+/', '-_'), '=');
    $tplPubJson = json_encode(['template-k1' => $tplPubB64Url], JSON_UNESCAPED_SLASHES);
    file_put_contents($tplEnvFile, "export FLEXCRM_TEMPLATE_SIGNING_SECRET_KEY='{$tplSecB64Url}'\nexport FLEXCRM_TEMPLATE_PUBLIC_KEYS='{$tplPubJson}'\n");
}

// 5. Shared env files for central/crm runtime
file_put_contents('/run/secrets/shared/crm-runtime.env',
    "export TENANT_ROUTE_PUBLIC_KEYS='{$routePublicKeysJson}'\n".
    "export ENTITLEMENTS_ED25519_PUBLIC_KEYS='{$entPublicKeysJson}'\n"
);
PHP

# shellcheck disable=SC1091
source /run/secrets/central/template-signing/signing.env
# shellcheck disable=SC1091
source /run/secrets/shared/crm-runtime.env

# Export FLEXCRM_DB_PASSWORD_<ROLE> for all 26 PostgreSQL login roles
eval "$(php -r '
require "/opt/flexcrm/modules/central/Provisioning/src/Domain/ClusterRoleCatalog.php";
$pass = getenv("DEV_DB_PASS") ?: (getenv("FLEXCRM_DEV_DB_PASS") ?: "FlexCrmDevDb2026!");
foreach (FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog::loginRoleNames() as $role) {
    echo "export FLEXCRM_DB_PASSWORD_" . strtoupper($role) . "=" . escapeshellarg($pass) . "\n";
}
')"

echo "[dev-bootstrap] Ensuring control database ${CONTROL_DB} exists..."
if [ "$(PGPASSWORD="$PG_ADMIN_PASS" psql -h "$PG_HOST" -p "$PG_PORT" -U "$PG_ADMIN_USER" -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname = '${CONTROL_DB}'")" != "1" ]; then
  PGPASSWORD="$PG_ADMIN_PASS" psql -h "$PG_HOST" -p "$PG_PORT" -U "$PG_ADMIN_USER" -d postgres -v ON_ERROR_STOP=1 -c \
    "CREATE DATABASE \"${CONTROL_DB}\" WITH TEMPLATE template0 ENCODING 'UTF8' LOCALE_PROVIDER 'builtin' BUILTIN_LOCALE 'PG_UNICODE_FAST';"
fi

echo "[dev-bootstrap] Bootstrapping PG 19 cluster roles & control plane schema grants..."
APP_ENV=local \
DB_SSLMODE=require \
DB_HOST="$PG_HOST" \
DB_PORT="$PG_PORT" \
DB_DATABASE="$CONTROL_DB" \
DB_USERNAME="$PG_ADMIN_USER" \
DB_PASSWORD="$PG_ADMIN_PASS" \
php /opt/flexcrm/apps/central/artisan cp:roles:bootstrap --database="$CONTROL_DB" --plane=control --json

echo "[dev-bootstrap] Granting control database connect/create & installing btree_gist in ext..."
PGPASSWORD="$PG_ADMIN_PASS" psql -h "$PG_HOST" -p "$PG_PORT" -U "$PG_ADMIN_USER" -d "$CONTROL_DB" -v ON_ERROR_STOP=1 <<SQL
GRANT CONNECT ON DATABASE "${CONTROL_DB}" TO cp_runtime, cp_worker, cp_maintenance, cp_migrator, cp_owner, flexcrm_archiver, flexcrm_replicator;
GRANT CREATE ON DATABASE "${CONTROL_DB}" TO cp_owner, cp_migrator;
CREATE SCHEMA IF NOT EXISTS ext AUTHORIZATION cp_owner;
REVOKE ALL ON SCHEMA ext FROM PUBLIC;
GRANT USAGE ON SCHEMA ext TO cp_runtime, cp_worker, cp_maintenance, cp_migrator;
CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA ext;
SQL

echo "[dev-bootstrap] Running central control-plane migrations..."
APP_ENV=local \
DB_CONNECTION=control_plane \
DB_SSLMODE=require \
DB_HOST="$PG_HOST" \
DB_PORT="$PG_PORT" \
DB_DATABASE="$CONTROL_DB" \
DB_USERNAME=cp_migrator \
DB_PASSWORD="$FLEXCRM_DB_PASSWORD_CP_MIGRATOR" \
php /opt/flexcrm/apps/central/artisan migrate --force

echo "[dev-bootstrap] Checking sealed golden template v1..."
TEMPLATE_EXISTS="$(PGPASSWORD="$PG_ADMIN_PASS" psql -h "$PG_HOST" -p "$PG_PORT" -U "$PG_ADMIN_USER" -d "$CONTROL_DB" -tAc "SELECT 1 FROM provisioning.tenant_pg_templates WHERE version = 1 LIMIT 1" || true)"
if [ "$TEMPLATE_EXISTS" != "1" ]; then
  # Clean any aborted staging database from an earlier interrupted run
  PGPASSWORD="$PG_ADMIN_PASS" psql -h "$PG_HOST" -p "$PG_PORT" -U "$PG_ADMIN_USER" -d "$CONTROL_DB" -v ON_ERROR_STOP=1 -c \
    "DROP DATABASE IF EXISTS template_flexcrm_build_1 WITH (FORCE);"
  echo "[dev-bootstrap] Building & sealing golden template_flexcrm_v1..."
  APP_ENV=testing \
  FLEXCRM_TEST_RUN_ID=deadbeef \
  FLEXCRM_TEST_ALLOWED_DB_HOSTS=postgres,127.0.0.1 \
  DB_SSLMODE=require \
  DB_HOST="$PG_HOST" \
  DB_PORT="$PG_PORT" \
  DB_DATABASE="$CONTROL_DB" \
  DB_USERNAME="$PG_ADMIN_USER" \
  DB_PASSWORD="$PG_ADMIN_PASS" \
  php /opt/flexcrm/apps/central/artisan flexcrm:template:build 1 --signing-kid=template-k1 --json
fi

echo "[dev-bootstrap] Provisioning configured tenant & admin owner..."
APP_ENV=local \
DB_SSLMODE=require \
DB_HOST="$PG_HOST" \
DB_PORT="$PG_PORT" \
DB_DATABASE="$CONTROL_DB" \
DB_USERNAME="$PG_ADMIN_USER" \
DB_PASSWORD="$PG_ADMIN_PASS" \
DB_ADMIN_USER="$PG_ADMIN_USER" \
DB_ADMIN_PASSWORD="$PG_ADMIN_PASS" \
php /opt/flexcrm/apps/central/artisan cp:tenant:provision \
  --pg-host="$PG_HOST" \
  --pg-port="$PG_PORT" \
  --extra-roles=employee \
  --json

echo "[dev-bootstrap] Applying workspace policy to the configured local tenant..."
tenant_db="$(bash /opt/flexcrm/dev-workspace/tenant-binding.sh)"
PGPASSWORD="$PG_ADMIN_PASS" psql -X -h "$PG_HOST" -p "$PG_PORT" -U "$PG_ADMIN_USER" -d "$tenant_db" \
  -v ON_ERROR_STOP=1 -f /opt/flexcrm/dev-workspace/projects.sql

echo "[dev-bootstrap] Bootstrapping Files directory projections & default company drive..."
PGPASSWORD="$PG_ADMIN_PASS" psql -X -h "$PG_HOST" -p "$PG_PORT" -U "$PG_ADMIN_USER" -d "$tenant_db" \
  -v ON_ERROR_STOP=1 -f /opt/flexcrm/dev-workspace/files-bootstrap.sql

echo "[dev-bootstrap] Syncing canonical files field policies from access-catalog.json..."
php -r '
$catalogPath = "/opt/flexcrm/architecture/manifests/access-catalog.json";
if (!is_file($catalogPath)) { exit(0); }
$c = json_decode((string) file_get_contents($catalogPath), true, flags: JSON_THROW_ON_ERROR);
$grants = $c["presets"]["system.account_owner"]["grants"] ?? [];
$lines = ["BEGIN;", "SET LOCAL ROLE crm_core_maintenance;", "SELECT set_config(\x27flexcrm.company_mode\x27, \x27system\x27, true), set_config(\x27flexcrm.allow_system_seed\x27, \x27on\x27, true);"];
foreach (["files.objects.read", "files.objects.write"] as $perm) {
    if (!isset($grants[$perm]["field_policy"])) { continue; }
    $json = str_replace("\x27", "\x27\x27", json_encode($grants[$perm]["field_policy"], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $lines[] = "UPDATE access.role_permissions rp SET field_policy_json = \x27{$json}\x27::jsonb, fls_overrides = \x27{}\x27::jsonb FROM access.roles r WHERE r.id = rp.role_id AND r.code = \x27company_owner\x27 AND rp.permission_key = \x27{$perm}\x27 AND (rp.field_policy_json IS DISTINCT FROM \x27{$json}\x27::jsonb OR rp.fls_overrides IS DISTINCT FROM \x27{}\x27::jsonb);";
}
$lines[] = "COMMIT;";
echo implode("\n", $lines)."\n";
' | PGPASSWORD="$PG_ADMIN_PASS" psql -X -h "$PG_HOST" -p "$PG_PORT" -U "$PG_ADMIN_USER" -d "$tenant_db" -v ON_ERROR_STOP=1

chown -R 10001:10001 /run/secrets/central /run/secrets/crm /run/secrets/shared
chmod -R u+rX,go-rwx /run/secrets/central /run/secrets/crm
chmod -R a+rX /run/secrets/shared

echo "[dev-bootstrap] Bootstrap completed successfully."
