<?php

declare(strict_types=1);

return [
    'default' => env('DB_CONNECTION', 'pgsql'),
    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'flexcrm_box'),
            'username' => env('DB_USERNAME', 'crm_core_runtime'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'org,access,sales,crm,tasks,smart_process,workflows,calendar,attendance,office_ops,commerce,sites,mod,vert_construction,settings,entities,views,projects,boards,vert_hospitality,pg_temp',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            'options' => [
                \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        ],
    ],
];
