<?php

declare(strict_types=1);

$username = env('DB_USERNAME');
if (!is_string($username) || trim($username) === '') {
    throw new RuntimeException('DB_USERNAME must specify the PostgreSQL role for this process.');
}

return [
    'default' => env('DB_CONNECTION', 'pgsql'),
    'connections' => [
        'central' => require dirname(__DIR__, 2).'/queue-store.php',
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'files'),
            'username' => $username,
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'files,ext,pg_temp',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            'options' => [
                \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
            ],
        ],
    ],
    'migrations' => 'meta.schema_migrations',
    'redis' => [
        'client' => env('REDIS_CLIENT', 'phpredis'),
        // Only the credential of this process is mounted. Redis ACLs separate enqueue and claim.
        'files_owner' => [
            'scheme' => 'tls',
            'host' => env('FILES_OWNER_REDIS_HOST'),
            'port' => (int) env('FILES_OWNER_REDIS_PORT', 6379),
            'username' => env('FILES_OWNER_REDIS_USER'),
            'password' => env('FILES_OWNER_REDIS_PASSWORD'),
            'context' => ['stream' => [
                'cafile' => env('FILES_OWNER_REDIS_CA'),
                'verify_peer' => true,
                'verify_peer_name' => true,
            ]],
            'max_retries' => 0,
            'timeout' => 0.1,
            'read_timeout' => 0.25,
        ],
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
            'prefix' => 'central_',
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
