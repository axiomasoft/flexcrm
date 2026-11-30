<?php

declare(strict_types=1);

return [
    'driver' => 'redis',
    'lifetime' => (int) env('SESSION_LIFETIME', 120),
    'expire_on_close' => false,
    'encrypt' => false,
    'connection' => 'session',
    'store' => 'flexcrm_session',
    'cookie' => env('SESSION_COOKIE', 'flexcrm_session'),
    'path' => '/',
    'domain' => env('SESSION_DOMAIN'),
    'secure' => env('SESSION_SECURE_COOKIE', true),
    'http_only' => true,
    'same_site' => env('SESSION_SAME_SITE', 'lax'),
];
