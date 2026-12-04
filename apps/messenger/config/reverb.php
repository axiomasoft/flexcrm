<?php

declare(strict_types=1);

$rawOrigins = array_values(array_filter(array_map('trim', explode(',', (string) env('REVERB_ALLOWED_ORIGINS', 'app.flex1.ru')))));
$origins = [];
foreach ($rawOrigins as $origin) {
    if ($origin === '*' || str_contains($origin, '*')) {
        throw new InvalidArgumentException('Reverb allowed origins must never contain wildcards.');
    }
    $hostOnly = str_contains($origin, '://') ? parse_url($origin, PHP_URL_HOST) : $origin;
    if (!is_string($hostOnly) || $hostOnly === '' || preg_match('/\A[a-z0-9.-]+\z/i', $hostOnly) !== 1) {
        throw new InvalidArgumentException('Reverb allowed origins must be explicit hostnames or http/https URLs.');
    }
    $origins[] = strtolower($hostOnly);
}
if ($origins === []) {
    throw new InvalidArgumentException('Reverb allowed origins must not be empty.');
}

$internalPublishUrl = (string) env('REVERB_INTERNAL_PUBLISH_URL', 'http://reverb:8081');
$parsedPublish = parse_url($internalPublishUrl);
if (!is_array($parsedPublish) || !in_array($parsedPublish['scheme'] ?? '', ['http', 'https'], true) || !is_string($parsedPublish['host'] ?? null) || $parsedPublish['host'] === '') {
    throw new InvalidArgumentException('REVERB_INTERNAL_PUBLISH_URL must be a valid internal HTTP/HTTPS URL.');
}

$publicScheme = (string) env('REVERB_PUBLIC_SCHEME', 'https');
if (!in_array($publicScheme, ['http', 'https'], true)) {
    throw new InvalidArgumentException('REVERB_PUBLIC_SCHEME must be http or https.');
}
$publicHost = env('REVERB_PUBLIC_HOST', $origins[0]);
if (!is_string($publicHost) || $publicHost === '' || preg_match('/\A[a-z0-9.-]+\z/i', $publicHost) !== 1) {
    throw new InvalidArgumentException('REVERB_PUBLIC_HOST must be an explicit hostname.');
}

$credentials = require __DIR__.'/broadcasting.php';

return [
    'default' => 'reverb',
    'endpoints' => [
        'listen_host' => env('REVERB_SERVER_HOST', '0.0.0.0'),
        'listen_port' => (int) env('REVERB_SERVER_PORT', 8081),
        'internal_publish_url' => rtrim($internalPublishUrl, '/'),
        'public_host' => $publicHost,
        'public_scheme' => $publicScheme,
        'public_port' => (int) env('REVERB_PUBLIC_PORT', $publicScheme === 'https' ? 443 : 80),
        'pg_pubsub_forbidden' => true,
    ],
    'servers' => [
        'reverb' => [
            'host' => env('REVERB_SERVER_HOST', '0.0.0.0'),
            'port' => (int) env('REVERB_SERVER_PORT', 8081),
            'path' => '',
            'hostname' => $publicHost,
            'options' => ['tls' => []],
            'max_request_size' => 10000,
            'scaling' => [
                'enabled' => filter_var(env('REVERB_SCALING_ENABLED', true), FILTER_VALIDATE_BOOL),
                'channel' => 'flexcrm:messenger:reverb',
                'server' => require dirname(__DIR__, 3).'/modules/messenger/Notifications/config/reverb-state.php',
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
