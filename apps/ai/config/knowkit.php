<?php

declare(strict_types=1);

use KnowKit\Bridge\Mcp\Server\StatelessMcpServer;

return [
    'migrations' => ['publish' => false],
    'storage' => [
        'schema' => 'ai_knk',
        'extension_schema' => 'ext',
        'tenant_blob_root' => env('KNOWKIT_TENANT_BLOB_ROOT', ''),
        'catalog_blob_root' => env('KNOWKIT_CATALOG_BLOB_ROOT', ''),
        'local_embedding_url' => env('KNOWKIT_LOCAL_EMBEDDING_URL', ''),
        'embedding_space_digest' => env('KNOWKIT_EMBEDDING_SPACE_DIGEST', ''),
    ],
    'catalog_connection' => [
        'driver' => 'pgsql',
        'host' => env('KNOWKIT_CATALOG_HOST', '127.0.0.1'),
        'port' => env('KNOWKIT_CATALOG_PORT', '5432'),
        'database' => 'flexcrm_catalogs',
        'username' => 'catalog_ro_runtime',
        'password' => env('KNOWKIT_CATALOG_PASSWORD', ''),
        'charset' => 'utf8',
        'search_path' => 'knk_cat,ext,pg_temp',
        'sslmode' => env('KNOWKIT_CATALOG_SSLMODE', 'verify-full'),
    ],
    'catalog_signing_keys' => array_filter([
        (string) env('KNOWKIT_CATALOG_SIGNING_KEY_ID', '') => (string) env('KNOWKIT_CATALOG_SIGNING_PUBLIC_KEY', ''),
    ]),
    'catalog_vocabulary' => [
        'гост', 'снип', 'гэсн', 'фснб', 'технический', 'строительство', 'смета', 'сметные',
        'норматив', 'нормативы', 'бетон', 'сталь', 'фундамент', 'монтаж', 'ремонт',
        'кровля', 'грунт', 'строительные', 'правила', 'стандарт', 'расценки',
    ],
    'ocr_worker' => [
        'endpoint' => env('KNOWKIT_DOCLING_URL', 'http://knowkit-docling:8090'),
        'max_concurrent_per_account' => 2,
        'caps' => ['max_file_size_bytes' => 20_971_520, 'max_num_pages' => 100, 'images_scale' => 1.0],
        'queues' => ['fast' => 'rag-ingest-fast', 'ocr' => 'rag-ingest-ocr', 'bulk' => 'rag-ingest-bulk'],
    ],
    'mcp_bridge' => [
        'server' => StatelessMcpServer::class,
        'protocol_version' => '2026-07-28',
        'legacy_shim' => '2025-11-25',
        'verify_routing_headers' => true,
        'cache_scope' => 'principal',
        'cache_scopes' => ['global', 'tenant', 'principal', 'none'],
        'discover_ttl_ms' => 30_000,
        'packman_slot' => 'knowkit.mcp.tools',
        'sunset' => 'Wed, 28 Jul 2027 00:00:00 GMT',
        'resource_url' => env('AI_MCP_RESOURCE_URL', ''),
        'resource_metadata_url' => env('AI_MCP_RESOURCE_METADATA_URL', ''),
        // The MCP issuer signs the subject, active-role epochs and four catalog policy claims.
        'issuer' => env('AI_MCP_OAUTH_ISSUER', ''),
        'origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('AI_MCP_ORIGINS', ''))))),
        'public_keys' => array_filter([
            (string) env('AI_MCP_OAUTH_KEY_ID', '') => (string) env('AI_MCP_OAUTH_ED25519_PUBLIC_KEY', ''),
        ]),
        'redis_connection' => 'default',
        'wire_origins' => [
            'crm' => env('AI_MCP_CRM_WIRE_ORIGIN', ''),
            'files' => env('AI_RAG_FILES_WIRE_ORIGIN', ''),
            'central' => env('AI_RAG_CENTRAL_WIRE_ORIGIN', ''),
        ],
        'role_cohorts' => [
            'default' => [
                'sales_get_entity_card', 'sales_list_timeline', 'sales_search_deals',
                'sales_find_duplicates', 'sales_get_pipeline_analytics',
            ],
        ],
    ],
];
