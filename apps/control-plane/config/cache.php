<?php

declare(strict_types=1);

return [
    'default' => 'tenant',
    'limiter' => 'central',
    'serializable_classes' => false,
    'stores' => [
        'array' => ['driver' => 'array', 'serialize' => false],
        'tenant' => ['driver' => 'redis', 'connection' => 'redis-tenant', 'lock_connection' => 'redis-tenant', 'prefix' => 't:'],
        'central' => ['driver' => 'redis', 'connection' => 'redis-central', 'lock_connection' => 'redis-central', 'prefix' => 'cp:'],
        'flexcrm_session' => ['driver' => 'redis', 'connection' => 'redis-session', 'lock_connection' => 'redis-session', 'prefix' => 'sess:'],
    ],
];
