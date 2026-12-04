<?php

declare(strict_types=1);

$isTesting = env('APP_ENV') === 'testing';

return [
    'strict_profile' => true,
    'mode' => 'durable',
    'hub' => [
        'url' => env('VAULTER_COLLAB_URL', 'ws://localhost:1234'),
        'issuer' => env('VAULTER_COLLAB_ISSUER', 'flexcrm-office-files'),
        'jwt_keys' => env('VAULTER_COLLAB_JWT_KEYS') ?: ($isTesting ? ['test-k1' => 'test-collab-jwt-signing-key-32-bytes-minimum!!'] : null),
        'jwt_active_kid' => env('VAULTER_COLLAB_JWT_ACTIVE_KID') ?: ($isTesting ? 'test-k1' : null),
        'webhook_secret' => env('VAULTER_COLLAB_WEBHOOK_SECRET') ?: ($isTesting ? 'test-collab-webhook-secret-32-bytes-minimum!!' : null),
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
