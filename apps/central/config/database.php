<?php

declare(strict_types=1);

use Illuminate\Support\ConfigurationUrlParser;

$username = env('DB_USERNAME');
if (!is_string($username) || trim($username) === '') {
    throw new RuntimeException('DB_USERNAME must specify the PostgreSQL role for this process.');
}

$controlPlane = [
    'driver' => 'pgsql',
    'host' => env('DB_HOST', '127.0.0.1'),
    'port' => env('DB_PORT', '5432'),
    'database' => env('DB_DATABASE', 'flexcrm_control'),
    'username' => $username,
    'password' => env('DB_PASSWORD', ''),
    'charset' => 'utf8',
    'prefix' => '',
    'prefix_indexes' => true,
    'search_path' => 'provisioning,identity,entitlements,billing,ai_metering,integration,ext,pg_temp',
    'sslmode' => env('DB_SSLMODE', 'prefer'),
    'options' => [
        \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
        PDO::ATTR_PERSISTENT => false,
        PDO::ATTR_EMULATE_PREPARES => false,
    ],
];
$url = env('DB_URL');
if ($url !== null && $url !== '') {
    $resolved = (new ConfigurationUrlParser())->parseConfiguration(['url' => $url] + $controlPlane);
    if ($resolved['driver'] !== 'pgsql' || $resolved['username'] !== $username) {
        throw new RuntimeException('DB_URL must use PostgreSQL and the explicit DB_USERNAME role.');
    }
    if (!is_string($resolved['host']) || $resolved['host'] === '' || str_contains($resolved['host'], ',')
        || !is_string($resolved['database']) || $resolved['database'] === '') {
        throw new RuntimeException('DB_URL must resolve to one explicit PostgreSQL host and database.');
    }
    // Resolve one endpoint for the migration repository and both host migrations.
    // Keep connection security options and schema search paths pinned by this config.
    $controlPlane = array_replace($controlPlane, array_intersect_key($resolved, array_flip([
        'host', 'port', 'database', 'password', 'sslmode', 'sslrootcert', 'sslcert', 'sslkey', 'application_name',
    ])));
}
$guard = [
    'environments' => ['local', 'testing', 'staging'],
    'host_allowlist_config' => 'flexcrm.guards.destructive_host_allowlist',
    'host_allowlist' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('FLEXCRM_TEST_ALLOWED_DB_HOSTS', '')),
    ))),
    'database_patterns' => ['/\Aflexcrm_test_[0-9a-f]{8}_/', '/\Atemplate_flexcrm_build_/'],
    'comment_prefix' => 'flexcrm-test-run:',
    'confirm_env' => 'FLEXCRM_CONFIRM_DESTRUCTIVE_DB',
];

$billingUser = env('BILLIUM_DB_USERNAME', $username === 'cp_worker' ? 'cp_worker' : 'cp_runtime');
if (!in_array($billingUser, ['cp_runtime', 'cp_worker'], true)) {
    throw new RuntimeException('BILLIUM_DB_USERNAME must be cp_runtime or cp_worker.');
}
$billing = array_replace($controlPlane, [
    'host' => env('BILLIUM_DB_HOST', $controlPlane['host']),
    'port' => env('BILLIUM_DB_PORT', $controlPlane['port']),
    'username' => $billingUser,
    'password' => env('BILLIUM_DB_PASSWORD', $username === $billingUser ? $controlPlane['password'] : ''),
    'search_path' => 'billing, ext, pg_temp',
    'application_name' => 'central-billing',
]);
$billingMaintenance = array_replace($controlPlane, [
    'host' => env('BILLIUM_OUTBOX_MAINTENANCE_DB_HOST', $controlPlane['host']),
    'port' => env('BILLIUM_OUTBOX_MAINTENANCE_DB_PORT', $controlPlane['port']),
    'username' => 'cp_maintenance',
    'password' => env('BILLIUM_OUTBOX_MAINTENANCE_DB_PASSWORD', $username === 'cp_maintenance' ? $controlPlane['password'] : ''),
    'search_path' => 'billing, ext, pg_temp',
    'application_name' => 'central-billing-outbox-maintenance',
]);

return [
    'default' => env('DB_CONNECTION', 'pgsql'),
    'connections' => [
        'pgsql' => $controlPlane,
        'central' => $controlPlane,
        'control_plane' => array_replace($controlPlane, ['migration_down_guard' => $guard]),
        'billing' => $billing,
        'billing_outbox_maintenance' => $billingMaintenance,
        'tenant_pg_catalog' => array_replace($controlPlane, [
            'search_path' => 'provisioning,pg_temp',
            'migration_down_guard' => $guard,
        ]),
    ],
    'migrations' => [
        'table' => 'integration.migrations',
        'update_date_on_publish' => true,
    ],
    'redis' => [
        'client' => env('REDIS_CLIENT', 'phpredis'),
        'default' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],
        'cache' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '0'),
        ],
        'central' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CENTRAL_DB', '1'),
        ],
        'session' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_SESSION_DB', '2'),
        ],
    ],
];
