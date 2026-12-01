<?php

declare(strict_types=1);

return [
    'clamav_socket' => env('VAULTER_CLAMAV_SOCKET', 'unix:///run/clamav/clamd.ctl'),
    'scan_queue_retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 180),
    's3_backend' => env('VAULTER_S3_BACKEND'),
    's3' => [
        'driver' => 's3',
        'region' => env('VAULTER_S3_REGION'),
        'bucket' => env('VAULTER_S3_BUCKET'),
        'endpoint' => env('VAULTER_S3_ENDPOINT'),
        'key' => env('VAULTER_S3_ACCESS_KEY_ID'),
        'secret' => env('VAULTER_S3_SECRET_ACCESS_KEY'),
        'use_path_style_endpoint' => true,
        'throw' => true,
    ],
    'kek_dir' => env('VAULTER_KEK_DIR', '/run/secrets/files/vaulter'),
    'active_kek' => env('VAULTER_ACTIVE_KEK'),
];
