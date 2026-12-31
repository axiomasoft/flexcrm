<?php

declare(strict_types=1);

return [
    'topology' => 'modular-box',
    'edition' => env('FLEXCRM_BOX_EDITION', 'box-crm'),
    'cms_enabled' => in_array(env('FLEXCRM_BOX_EDITION', 'box-crm'), ['box-crm-cms', 'box-crm-cms-store'], true),
    'store_enabled' => env('FLEXCRM_BOX_EDITION', 'box-crm') === 'box-crm-cms-store',
    'database_name' => env('DB_DATABASE', 'flexcrm_box'),
    'pm_max_requests' => 1,
    'octane_forbidden' => true,
    'binding' => [
        'algorithm' => 'ed25519',
        'key_path' => env('FLEXCRM_BOX_BINDING_KEY_PATH', 'storage/app/box/binding.key'),
        'pub_path' => env('FLEXCRM_BOX_BINDING_PUB_PATH', 'storage/app/box/binding.pub'),
    ],
    'license' => [
        'account_id' => env('FLEXCRM_BOX_ACCOUNT_ID', '01940000-0000-7000-8000-000000000001'),
        'plan_code' => env('FLEXCRM_BOX_PLAN_CODE', 'box-standard'),
        'enabled_modules' => ['crm', 'files', 'messenger', 'feed', 'ai', 'sites'],
        'max_seats' => (int) env('FLEXCRM_BOX_MAX_SEATS', 50),
        'max_storage_bytes' => (int) env('FLEXCRM_BOX_MAX_STORAGE_BYTES', 10737418240),
        'ai_token_budget_monthly' => (int) env('FLEXCRM_BOX_AI_TOKEN_BUDGET', 10000000),
        'expires_at' => env('FLEXCRM_BOX_LICENSE_EXPIRES_AT', '2030-01-01T00:00:00Z'),
    ],
];
