<?php

declare(strict_types=1);

$username = env('DB_USERNAME');
if (!is_string($username) || trim($username) === '') {
    throw new RuntimeException('DB_USERNAME must specify the PostgreSQL role for this process.');
}

$searchPath = require __DIR__.'/tenant.php';
$searchPath = implode(',', $searchPath['database_search_path']);
$connection = [
    'driver' => 'pgsql',
    'host' => env('DB_HOST', '127.0.0.1'),
    'port' => env('DB_PORT', '5432'),
    'database' => env('DB_DATABASE', 'crm'),
    'username' => $username,
    'password' => env('DB_PASSWORD', ''),
    'charset' => 'utf8',
    'prefix' => '',
    'prefix_indexes' => true,
    'sslmode' => env('DB_SSLMODE', 'verify-full'),
    'options' => [
        \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
        PDO::ATTR_PERSISTENT => false,
        PDO::ATTR_EMULATE_PREPARES => false,
    ],
];
$keys = env('TENANT_ROUTE_PUBLIC_KEYS', '{}');
if (!is_string($keys)) {
    throw new RuntimeException('TENANT_ROUTE_PUBLIC_KEYS must be a JSON object.');
}
$routeKeys = json_decode((new \FlexChassis\Wire\Jcs\JcsCanonicalizer())->canonicalize($keys, zeroFloat: true), false, 4, JSON_THROW_ON_ERROR);
if (!$routeKeys instanceof stdClass || array_filter(get_object_vars($routeKeys), 'is_string') !== get_object_vars($routeKeys)) {
    throw new RuntimeException('TENANT_ROUTE_PUBLIC_KEYS must map key IDs to public keys.');
}

return [
    'tenant_route_keys' => get_object_vars($routeKeys),
    'default' => env('DB_CONNECTION', 'pgsql'),
    'connections' => [
        'pgsql' => [...$connection, 'url' => env('DB_URL'), 'search_path' => $searchPath],
        'tenant_http' => [...$connection, 'driver' => 'tenant-guarded-pgsql', 'username' => 'crm_core_runtime'],
        'tenant_queue' => [...$connection, 'driver' => 'tenant-guarded-pgsql', 'username' => 'crm_core_worker'],
        'tenant_direct' => [
            ...$connection,
            'host' => env('DB_TENANT_DIRECT_HOST', $connection['host']),
            'port' => 5432,
            'username' => env('DB_TENANT_DIRECT_USERNAME'),
            'password' => env('DB_TENANT_DIRECT_PASSWORD'),
            'search_path' => $searchPath,
            'sslmode' => env('DB_SSLMODE', 'verify-full'),
        ],
        'central' => [
            ...$connection,
            'url' => null,
            'host' => env('DB_CENTRAL_HOST', $connection['host']),
            'port' => env('DB_CENTRAL_PORT', '5432'),
            'database' => env('DB_CENTRAL_DATABASE'),
            'username' => env('DB_CENTRAL_USERNAME'),
            'password' => env('DB_CENTRAL_PASSWORD'),
            'search_path' => 'integration,ext,pg_temp',
        ],
    ],
    'migrations' => 'meta.schema_migrations',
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
        'redis-central' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CENTRAL_DB', '1'),
            'prefix' => env('REDIS_CENTRAL_PREFIX', ''),
        ],
        'session' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_SESSION_DB', '2'),
        ],
    ],
];
