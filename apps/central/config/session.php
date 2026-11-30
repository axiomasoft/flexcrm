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
    'secure' => true,
    'http_only' => true,
    'same_site' => 'lax',
    'partitioned' => false,
];
