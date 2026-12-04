<?php

declare(strict_types=1);

$environment = env('BILLIUM_ENVIRONMENT', 'test');
if (!in_array($environment, ['test', 'live'], true)) {
    throw new RuntimeException('BILLIUM_ENVIRONMENT must be test or live.');
}

return [
    'environment' => $environment,
    'schema' => 'billing',
    'connection' => 'control_plane',
    'auto_load_migrations' => false,
    'outbox' => ['maintenance_connection' => 'billing_outbox_maintenance'],
    'modules' => [
        'composition' => 'standalone-billium',
        'enabled' => ['platform', 'ledger', 'usage', 'rating', 'schedule', 'documents', 'collection', 'execution'],
    ],
    'execution' => ['outgoing_enabled' => false],
];
