<?php

declare(strict_types=1);

return [
    'secrets_dir' => env('FLEXCRM_SECRETS_DIR', '/run/secrets/feed'),
    'cells' => ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
    'control_plane_cell' => 'central',
    'redis_prefix' => 'feed_',
    'queue_namespace' => 'feed',
    'role_to_cell_map' => [
        'crm_core_runtime' => 'crm',
        'crm_core_worker' => 'crm',
        'office_files_runtime' => 'files',
        'office_files_worker' => 'files',
        'messenger_runtime' => 'messenger',
        'messenger_worker' => 'messenger',
        'feed_runtime' => 'feed',
        'feed_worker' => 'feed',
        'ai_gateway_runtime' => 'ai',
        'ai_gateway_worker' => 'ai',
    ],
];
