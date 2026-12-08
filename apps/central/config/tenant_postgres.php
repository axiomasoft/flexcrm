<?php

declare(strict_types=1);

return [
    'template_public_keys' => json_decode((string) env('FLEXCRM_TEMPLATE_PUBLIC_KEYS', '{}'), true, flags: JSON_THROW_ON_ERROR),
    'storage' => [
        'anchor' => [
            'endpoint' => env('RECOVERY_ANCHOR_S3_ENDPOINT'),
            'region' => env('RECOVERY_ANCHOR_S3_REGION', 'us-east-1'),
            'bucket' => env('RECOVERY_ANCHOR_S3_BUCKET'),
            'prefix' => env('RECOVERY_ANCHOR_S3_PREFIX', 'recovery-anchor'),
            'access_key' => env('RECOVERY_ANCHOR_S3_ACCESS_KEY'),
            'secret_key' => env('RECOVERY_ANCHOR_S3_SECRET_KEY'),
        ],
        'archive' => [
            'endpoint' => env('ARCHIVE_S3_ENDPOINT'),
            'region' => env('ARCHIVE_S3_REGION', 'us-east-1'),
            'bucket' => env('ARCHIVE_S3_BUCKET'),
            'prefix' => env('ARCHIVE_S3_PREFIX', 'tenant-archives'),
            'access_key' => env('ARCHIVE_S3_ACCESS_KEY'),
            'secret_key' => env('ARCHIVE_S3_SECRET_KEY'),
        ],
        'allow_http' => env('APP_ENV') === 'testing' && env('TENANT_POSTGRES_S3_ALLOW_HTTP', false) === true,
    ],
    'archive' => [
        'destination_ref' => env('TENANT_ARCHIVE_DESTINATION_REF', 'archive:s3'),
        // Directory-format pg_dump requires a filesystem. This is a private network mount.
        'staging_mount' => env('TENANT_ARCHIVE_STAGING_MOUNT'),
        'pg_dump' => env('TENANT_ARCHIVE_PG_DUMP', '/usr/bin/pg_dump'),
        'tar' => env('TENANT_ARCHIVE_TAR', '/usr/bin/tar'),
        'clusters' => env('TENANT_ARCHIVE_CLUSTERS', '{}'),
    ],
];
