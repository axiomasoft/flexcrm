<?php

declare(strict_types=1);

return [
    'strict_profile' => true,
    'mode' => 'durable',
    'hub' => [
        'url' => env('VAULTER_COLLAB_URL', 'ws://localhost:1234'),
        'issuer' => env('VAULTER_COLLAB_ISSUER', 'flexcrm-office-files'),
        'jwt_keys' => env('VAULTER_COLLAB_JWT_KEYS'),
        'jwt_active_kid' => env('VAULTER_COLLAB_JWT_ACTIVE_KID'),
        'webhook_secret' => env('VAULTER_COLLAB_WEBHOOK_SECRET'),
        'token_ttl' => 300,
        'clock_skew' => 30,
        'timestamp_tolerance' => 300,
    ],
    'control' => [
        'transport' => 'redis',
        'redis' => ['connection' => 'collab_control'],
    ],
    'drain' => ['cache_store' => 'redis', 'max_append_tx' => 5],
];
