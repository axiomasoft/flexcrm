<?php

declare(strict_types=1);

return [
    'default' => 'tenant',
    'serializable_classes' => false,
    'stores' => [
        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],
        'tenant' => [
            'driver' => 'redis',
            'connection' => 'cache',
            'lock_connection' => 'cache',
        ],
        'central' => [
            'driver' => 'redis',
            'connection' => env('CENTRAL_CACHE_CONNECTION', 'redis-central'),
            'prefix' => env('CENTRAL_CACHE_PREFIX', 'cp:'),
        ],
        'flexcrm_session' => [
            'driver' => 'redis',
            'connection' => 'session',
            'prefix' => 'sess:',
        ],
    ],
    'prefix' => env('CACHE_PREFIX', 'flexcrm_cache_'),
];
