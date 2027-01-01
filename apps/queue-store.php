<?php

declare(strict_types=1);

// "central" is scoped to the current cell. Never inherit a tenant URL or its credentials.
return [
    'driver' => 'pgsql',
    'url' => null,
    'host' => env('DB_CENTRAL_HOST', env('DB_HOST', '127.0.0.1')),
    'port' => env('DB_CENTRAL_PORT', '5432'),
    'database' => env('DB_CENTRAL_DATABASE'),
    'username' => env('DB_CENTRAL_USERNAME'),
    'password' => env('DB_CENTRAL_PASSWORD'),
    'charset' => 'utf8',
    'prefix' => '',
    'prefix_indexes' => true,
    'sslmode' => env('DB_SSLMODE', 'verify-full'),
    'search_path' => 'integration,ext,pg_temp',
    'options' => [
        \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
        PDO::ATTR_PERSISTENT => false,
        PDO::ATTR_EMULATE_PREPARES => false,
    ],
];
