<?php

declare(strict_types=1);

return [
    'ddl_mode' => 'schema_set_managed',
    'ai_wire_origin' => env('FLEXCRM_AI_WIRE_ORIGIN', ''),
    'files_wire_origin' => env('FLEXCRM_FILES_WIRE_ORIGIN', ''),
    'manifests' => [],
    'reserved' => [],
    'aifina' => [
        'f1_read_only_profile' => (bool) env('FLEXCRM_AIFINA_F1_READ_ONLY', false),
        'environment' => env('FLEXCRM_AIFINA_ENV', 'cloud'),
        'owner_contact' => env('FLEXCRM_AIFINA_OWNER_CONTACT'),
        'adapter_version' => env('FLEXCRM_AIFINA_ADAPTER_VERSION', 'v1'),
        'ui_schema_version' => env('FLEXCRM_AIFINA_UI_SCHEMA_VERSION', 'aifina.ui/v2'),
        'transport_version' => env('FLEXCRM_AIFINA_TRANSPORT_VERSION', 'v1'),
        'enabled_company_ids' => [],
        'disabled_placements_by_company' => [],
        'proxyma' => [
            'base_url' => env('FLEXCRM_AIFINA_PROXYMA_BASE_URL', ''),
            'webhook_signing_secret' => env('FLEXCRM_AIFINA_WEBHOOK_SIGNING_SECRET', ''),
            'client_cert' => env('FLEXCRM_AIFINA_PROXYMA_CLIENT_CERT'),
            'client_key' => env('FLEXCRM_AIFINA_PROXYMA_CLIENT_KEY'),
            'client_key_passphrase' => env('FLEXCRM_AIFINA_PROXYMA_CLIENT_KEY_PASSPHRASE'),
            'ca_bundle' => env('FLEXCRM_AIFINA_PROXYMA_CA_BUNDLE'),
            'connect_timeout_ms' => (int) env('FLEXCRM_AIFINA_PROXYMA_CONNECT_TIMEOUT_MS', 1000),
        ],
    ],
];
