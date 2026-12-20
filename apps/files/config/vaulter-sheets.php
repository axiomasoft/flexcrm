<?php

declare(strict_types=1);

$snapshotBytes = 33_554_432;

return [
    // The host command commits workbook JSON through the bound document transaction.
    'max_snapshot_bytes' => $snapshotBytes,
    'inline_snapshot_bytes' => $snapshotBytes,
    'prefix' => 'api/v1/sheets',
    'runtime_url' => env('SHEETS_RUNTIME_URL', 'http://vaulter-sheets-runtime:3100'),
    'runtime_token_file' => env('SHEETS_RUNTIME_TOKEN_FILE', '/run/secrets/files/sheets_runtime.token'),
    'runtime_timeout_seconds' => 25,
    'replica_db_url' => env('SHEETS_REPLICA_DB_URL'),
    'lease_seconds' => 60,
    'realtime' => [
        'url' => env('SHEETS_REALTIME_URL', 'wss://sheets.flexcrm.local:3101'),
        'health_url' => env('SHEETS_REALTIME_HEALTH_URL', 'http://vaulter-sheets-realtime:3101/health'),
        'owner_token_file' => env('SHEETS_REALTIME_OWNER_TOKEN_FILE', '/run/secrets/files/sheets_realtime_owner.token'),
    ],
    'exchange' => [
        // No exchange worker is authorized to reconstruct host intents.
        'formats' => [],
        'max_import_bytes' => 33_554_432,
        'max_export_bytes' => 33_554_432,
        'max_active_per_actor' => 8,
        'lease_seconds' => 60,
        'keep_seconds' => 604_800,
        'queue_connection' => 'sheets-exchange',
    ],
];
