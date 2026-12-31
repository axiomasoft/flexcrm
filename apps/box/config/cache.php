<?php

declare(strict_types=1);

return [
    'default' => env('CACHE_STORE', 'redis'),
    'serializable_classes' => false,
    'stores' => [
        'array' => ['driver' => 'array', 'serialize' => false],
        'database' => ['driver' => 'database', 'table' => 'cache', 'lock_table' => 'cache_locks'],
        'redis' => ['driver' => 'redis', 'connection' => 'default', 'lock_connection' => 'default'],
    ],
    'prefix' => 'box_',
];
