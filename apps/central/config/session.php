<?php

declare(strict_types=1);

return [
    'driver' => 'redis',
    'lifetime' => 120,
    'expire_on_close' => false,
    'encrypt' => true,
    'connection' => 'redis-session',
    'store' => 'flexcrm_session',
    'cookie' => env('SESSION_COOKIE', 'flexcrm_session'),
    'path' => '/',
    'domain' => env('SESSION_DOMAIN'),
    'secure' => env('APP_ENV', 'production') === 'production'
        ? true
        : filter_var(env('SESSION_SECURE_COOKIE', true), FILTER_VALIDATE_BOOLEAN),
    'http_only' => true,
    'same_site' => 'lax',
    'partitioned' => false,
];
