<?php

declare(strict_types=1);

$secretDir = rtrim((string) env('FLEXCRM_SECRETS_DIR', '/run/secrets/comms'), '/');
$secretPath = env('REVERB_APP_SECRET_FILE', $secretDir.'/reverb_app_secret');
$secret = is_readable($secretPath) ? trim((string) file_get_contents($secretPath)) : env('REVERB_APP_SECRET');
$scheme = env('REVERB_SCHEME', 'http');

return [
    'default' => env('BROADCAST_CONNECTION', 'reverb'),
    'connections' => [
        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => $secret,
            'app_id' => env('REVERB_APP_ID', 'flexcrm'),
            'options' => [
                'host' => env('REVERB_HOST', 'reverb'),
                'port' => (int) env('REVERB_PORT', 8081),
                'scheme' => $scheme,
                'useTLS' => $scheme === 'https',
            ],
        ],
        'null' => [
            'driver' => 'null',
        ],
    ],
];
