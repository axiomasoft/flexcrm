<?php

declare(strict_types=1);

$username = env('DB_USERNAME');
if (!is_string($username) || trim($username) === '') {
    throw new RuntimeException('DB_USERNAME must specify the PostgreSQL role for this process.');
}

return [
    'default' => env('DB_CONNECTION', 'pgsql'),
    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'comms'),
            'username' => $username,
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'comms,social,audit,integration,ext,pg_temp',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            'options' => [
                \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
            ],
        ],
    ],
    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],
    'redis' => [
        'client' => env('REDIS_CLIENT', 'phpredis'),
        'reverb_state' => (require dirname(__DIR__, 3).'/modules/messenger/Notifications/config/reverb-state.php') + [
            'read_timeout' => 1,
            // Shared with the broker and jobs issued before the cell split.
            'prefix' => 'comms_',
        ],
        'default' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],
        'cache' => [
            // Erasure revokes the existing Messenger ACL epoch and unread counters.
            'prefix' => 'comms_',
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
