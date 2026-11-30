<?php

declare(strict_types=1);

return [
    'runtime_profile' => 'laravel-pg-database',
    'central_connection' => 'central',
    'database_search_path' => ['org', 'access', 'crm', 'tasks', 'office_ops', 'commerce', 'vert_construction', 'integration', 'ext', 'pg_temp'],
    'cache_stores' => ['tenant'],
    'central_cache_stores' => ['central'],
    'facilities' => [
        'database' => true,
        'cache' => true,
        'session' => false,
        'storage' => false,
    ],
    'storage_driver' => 's3',
    'shared' => [
        'session' => ['owner' => 'flexcrm:control-plane-idp', 'purpose' => 'Shared global identity sessions'],
        'storage' => ['owner' => 'flexcrm:office-files-vaulter', 'purpose' => 'Shared file custody'],
    ],
];
