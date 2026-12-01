<?php

declare(strict_types=1);

return [
    'modules' => [
        'connection' => 'tenant',
        'ddl_mode' => 'schema_set_managed',
        'tables' => [
            'modules' => 'org.mod_modules',
            'records' => 'org.mod_records',
            'lifecycle_log' => 'org.mod_lifecycle_log',
        ],
    ],
    'schema' => [
        'auto_load_migrations' => false,
        'ddl_mode' => 'schema_set_managed',
    ],
];
