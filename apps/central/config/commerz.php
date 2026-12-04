<?php

declare(strict_types=1);

return [
    'schema_scope' => 'central',
    'schema' => 'billing',
    'connection' => 'control_plane',
    'auto_load_migrations' => false,
    'table_prefix' => 'cmz_',
    'stock' => 'unlimited',
    'modules' => ['core', 'pricing', 'promotions', 'sales'],
    'catalog' => [],
    'pii_key_directory' => env('STOREFRONT_PII_KEYS_DIR', '/run/secrets/central/storefront'),
    'pii_key_id' => env('STOREFRONT_PII_KEY_ID', 'active'),
];
