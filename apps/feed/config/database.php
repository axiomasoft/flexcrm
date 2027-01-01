<?php

declare(strict_types=1);

use Flex\Kernel\Json\JcsCanonicalizer;

$username = env('DB_USERNAME');
if (!is_string($username) || trim($username) === '') {
    throw new RuntimeException('DB_USERNAME must specify the PostgreSQL role for this process.');
}

$routeKeys = json_decode(
    (new JcsCanonicalizer())->canonicalize(env('TENANT_ROUTE_PUBLIC_KEYS', '{}'), zeroFloat: true),
    true,
    4,
    JSON_THROW_ON_ERROR,
);

return [
    'default' => env('DB_CONNECTION', 'pgsql'),
    'tenant_route_keys' => is_array($routeKeys) ? $routeKeys : [],
    'connections' => [
        'central' => require dirname(__DIR__, 2).'/queue-store.php',
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'feed'),
            'username' => $username,
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'feed,audit,integration,ext,pg_temp',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            'options' => [
                \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
            ],
        ],
    ],
    'migrations' => 'meta.schema_migrations',
    'redis' => [
        'client' => env('REDIS_CLIENT', 'phpredis'),
        'default' => [
            'prefix' => 'feed_',
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],
        'cache' => [
            'prefix' => 'feed_cache_',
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
