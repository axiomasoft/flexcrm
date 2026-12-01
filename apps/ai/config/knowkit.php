<?php

declare(strict_types=1);

use KnowKit\Bridge\Mcp\Server\StatelessMcpServer;

return [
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
        'wire_origins' => ['crm' => env('AI_MCP_CRM_WIRE_ORIGIN', '')],
        'role_cohorts' => [
            'default' => [
                'crm_get_entity_summary', 'crm_get_timeline', 'crm_search_entities',
                'crm_check_duplicates', 'crm_get_analytics',
            ],
        ],
    ],
];
