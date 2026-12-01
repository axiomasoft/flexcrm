<?php

declare(strict_types=1);

$scheme = env('REVERB_REDIS_SCHEME', 'tcp');
$host = env('REVERB_REDIS_HOST', env('REDIS_HOST', 'redis'));
if (!in_array($scheme, ['tcp', 'tls'], true) || !is_string($host) || str_contains($host, '://')) {
    throw new InvalidArgumentException('Reverb Redis requires a hostname and a separate tcp or tls scheme.');
}

return [
    'url' => null,
    'scheme' => $scheme,
    'host' => $host,
    'port' => (int) env('REVERB_REDIS_PORT', env('REDIS_PORT', 6379)),
    'username' => env('REVERB_REDIS_USERNAME'),
    'password' => env('REVERB_REDIS_PASSWORD', env('REDIS_PASSWORD')),
    'database' => 4,
    'timeout' => 2,
];
