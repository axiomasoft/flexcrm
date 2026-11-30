<?php

declare(strict_types=1);

return [
    'default' => env('CACHE_STORE', 'redis'),
    'serializable_classes' => false,
    'stores' => [
        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],
        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_CACHE_CONNECTION', 'cache'),
            'lock_connection' => env('REDIS_CACHE_LOCK_CONNECTION', 'default'),
        ],
        'central' => [
            'driver' => 'redis',
            'connection' => env('REDIS_CENTRAL_CONNECTION', 'central'),
        ],
        'flexcrm_session' => [
            'driver' => 'redis',
            'connection' => env('REDIS_SESSION_CONNECTION', 'session'),
            'prefix' => 'sess:',
        ],
    ],
    'prefix' => env('CACHE_PREFIX', 'flexcrm_cache_'),
];
