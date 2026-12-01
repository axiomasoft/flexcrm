<?php

declare(strict_types=1);

$scheme = env('REVERB_REDIS_SCHEME', 'tcp');
$host = env('REVERB_REDIS_HOST', env('REDIS_HOST', 'redis'));
if (!in_array($scheme, ['tcp', 'tls'], true) || !is_string($host) || str_contains($host, '://')) {
    throw new InvalidArgumentException('Reverb Redis requires a hostname and a separate tcp or tls scheme.');
}
$rawOrigins = array_values(array_filter(array_map('trim', explode(',', (string) env('REVERB_ALLOWED_ORIGINS', 'app.flex1.ru')))));
$origins = [];
foreach ($rawOrigins as $origin) {
    $hostOnly = str_contains($origin, '://') ? parse_url($origin, PHP_URL_HOST) : $origin;
    if (!is_string($hostOnly) || $hostOnly === '' || preg_match('/\A[a-z0-9.-]+\z/i', $hostOnly) !== 1) {
        throw new InvalidArgumentException('Reverb allowed origins must be explicit hostnames or http/https URLs.');
    }
    $origins[] = $hostOnly;
}
if ($origins === []) {
    throw new InvalidArgumentException('Reverb allowed origins must not be empty.');
}
$credentials = require __DIR__.'/broadcasting.php';

return [
    'default' => 'reverb',
    'servers' => [
        'reverb' => [
            'host' => env('REVERB_SERVER_HOST', '0.0.0.0'),
            'port' => (int) env('REVERB_SERVER_PORT', 8081),
            'path' => '',
            'hostname' => env('REVERB_PUBLIC_HOST'),
            'options' => ['tls' => []],
            'max_request_size' => 10000,
            'scaling' => [
                'enabled' => filter_var(env('REVERB_SCALING_ENABLED', true), FILTER_VALIDATE_BOOL),
                'channel' => 'flexcrm:comms:reverb',
                'server' => [
                    'url' => null,
                    'scheme' => $scheme,
                    'host' => $host,
                    'port' => (int) env('REVERB_REDIS_PORT', env('REDIS_PORT', 6379)),
                    'username' => env('REVERB_REDIS_USERNAME'),
                    'password' => env('REVERB_REDIS_PASSWORD', env('REDIS_PASSWORD')),
                    'database' => 4,
                    'timeout' => 2,
                ],
            ],
            'pulse_ingest_interval' => 15,
            'telescope_ingest_interval' => 15,
        ],
    ],
    'apps' => [
        'provider' => 'config',
        'apps' => [$credentials['connections']['reverb'] + [
            'allowed_origins' => $origins,
            'ping_interval' => 30,
            'activity_timeout' => 60,
            'max_connections' => 25000,
            'max_message_size' => 10000,
            'accept_client_events_from' => 'none',
        ]],
    ],
];
