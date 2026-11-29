<?php

declare(strict_types=1);

use KnowKit\Domain\IsolationPreset;

/**
 * Canonical `knowkit/*` (`knowkit/laravel` + `knowkit/pgvector` + `knowkit/mcp-bridge`)
 * configuration for `apps/ai-gateway/config/knowkit.php`.
 *
 * Verified against `KnowKit\Laravel\KnowKitServiceProvider::buildManager()`, `ADR-053`, `ADR-054`, `ADR-058`,
 * `P0.5`, `L1-10`, `L1-12`, `L1-18`, `L1-19`, and `L2-29`:
 * 1. Isolated Tenant Schema `ai_knk`:
 *    - All 64 `knowkit` (`kk_ulid` `char(26)`) tables (`lexical_documents`, `vector_documents_halfvec`,
 *      `vector_documents_binary`, `resolution_artifacts`, `tombstones`, `outbox`, `inbox`, ...) live in
 *      tenant DB `acc_<hex>` schema `ai_knk` (`ENABLE + FORCE RLS`), physically isolated from `ai_agt`
 *      (eliminating `outbox`/`inbox` DDL collision).
 *    - `migrations.publish = false` + `packman.schema.auto_load_migrations = false` (`S21`; verified across
 *      `vendor/knowkit/*`, `vendor/agentools/*`, `vendor/axiomasoft/*`, `.private/*` per `L1-33`).
 * 2. Persistent `pgvector` HNSW & Parameterized `extension_schema => 'ext'` (`PR-KNK-3`, `L1-12`):
 *    - Eliminates per-query temp-table HNSW builds in `PdoVectorSearch`.
 *    - Upstream `P0.5` parameterizes `extension_schema => 'ext'` across DDL (`packages/pgvector/migrations/001_pgvector_schema.sql`),
 *      ingest writer (`PdoVectorWriter.php:83`), ANN search (`PdoVectorSearch`), and top-100 rescore — zero hardcoded `public.` vector ops.
 *    - Standard tenants (`<= 500k` chunks): persistent `ext.halfvec(1024)` (`ext.halfvec_cosine_ops`, `m=16, ef_construction=64`).
 *    - Large tenants (`> 500k` chunks) & central read-only `flexcrm_catalogs` (`knk_cat`): persistent `bit(1024)`
 *      (`ext.bit_hamming_ops`) + `ext.halfvec(1024)` top-100 rescore.
 *    - Every ANN query executes `SET LOCAL hnsw.iterative_scan = 'relaxed_order'`, `hnsw.max_scan_tuples = 20000`,
 *      `hnsw.scan_mem_multiplier = 2` so narrow RLS slices never yield silent empty top-K results.
 * 3. Unified Stateless PHP MCP Hub (`KnowKit\Bridge\Mcp\Server\StatelessMcpServer`, `PR-KNK-2`, `L1-18`, `L1-19`):
 *    - HTTP `POST`-only (`GET` SSE disabled, zero `Mcp-Session-Id`) supporting strictly:
 *      - `2026-07-28` (primary stateless AAIF: `Mcp-Method` required on all POSTs; `Mcp-Name` required on `tools/call`
 *        ONLY — omitted on `server/discover` & `tools/list`; mismatch fails closed with `400`/`-32020`; MRTR
 *        `resultType: 'complete' | 'input_required'`; `cacheScope` in `['global', 'tenant', 'principal', 'none']`; `ttlMs: 30000`).
 *      - `2025-11-25` (12-month stateless legacy `initialize` shim accepting legacy requests without `Mcp-Method`).
 *      - Any retired or unknown protocol revision is REJECTED fail-closed.
 *    - Hybrid Progressive Tool Discovery: 8 pinned tools (3 meta + 5 role-core) + append-only tail hydration;
 *      Packman slot `knowkit.mcp.tools`; recursive zero-float boundary-free schema lint (`W9`).
 * 4. 3-Stage Live ACL & Cross-DB Catalog Mounts (`PR-KNK-4`, `L1-10`, `L2-29`):
 *    - Explicitly binds upstream `KnowKit\Contracts\CatalogMountResolver` -> `FlexCrmCatalogMountResolver`
 *      (resolving `ai.ai_catalog_mounts` across two DBs: `acc_<hex>` -> `flexcrm_catalogs.knk_cat`, zero same-DB FK)
 *      and `KnowKit\Contracts\EvidenceAclChecker` -> `FlexCrmEvidenceAclChecker` (Stage 3 JIT disclosure re-check
 *      before emitting `@@ATOM_N@@` citations).
 *    - Stage 2 pre-rerank `FlexCrmBatchAclFilter` wraps real `Vaulter\Drive\Access\AccessResolver::evaluateMany()`
 *      and `AzGuard\Contracts\Panels\PanelAccess::decideMany()` (`L2-29`).
 * 5. Fair-Queued Docling OCR (`<= 2` workers/account, calibrated to observed `19.08s p50/page`):
 *    - Dedicated queues `rag-ingest-fast`, `rag-ingest-ocr`, `rag-ingest-bulk` + PhantomLint Layer-1 PDF sanitization.
 */
return [
    // Native `KnowKitServiceProvider` keys:
    'default' => env('KNOWKIT_DEFAULT_INSTANCE', 'tenant_rag'),

    'instances' => [
        'tenant_rag' => [
            'profile' => env('KNOWKIT_TENANT_PROFILE_JSON'),
            'preset' => IsolationPreset::HierarchicalWithMounts->value,
            'credentials' => [
                'database' => 'TENANT_DB_CONNECTION',
                'embeddings' => 'AGENTHUB_API_KEY',
            ],
            'http' => [
                // Mounted explicitly by `AiGatewayServiceProvider` (`withEvents(discover: false)`), never via auto-discovery.
                'enabled' => false,
                'registrar' => \KnowledgeRag\Infrastructure\KnowKit\FlexCrmMcpRouteRegistrar::class,
            ],
            'jobs' => [
                'enabled' => true,
            ],
        ],
        'curated_catalogs' => [
            'profile' => env('KNOWKIT_CATALOG_PROFILE_JSON'),
            'preset' => IsolationPreset::SingleLocal->value,
            'credentials' => [
                'database' => 'CATALOGS_RO_DB_CONNECTION',
            ],
            'http' => [
                'enabled' => false,
                'registrar' => null,
            ],
            'jobs' => [
                'enabled' => false,
            ],
        ],
    ],

    // S21: host manages all `ai_knk` DDL via explicit Laravel PHP migrations; never publish/auto-load vendor migrations.
    'migrations' => [
        'publish' => false,
    ],

    'commands' => [
        'enabled' => false,
    ],

    // FlexCRM isolated PG 19 + pgvector storage & cross-DB catalog mounts (`ADR-057`, `ADR-058`, `L1-10`, `L1-12`):
    'storage' => [
        'connection' => env('KNOWKIT_DB_CONNECTION', 'tenant'),
        'schema' => env('KNOWKIT_DB_SCHEMA', 'ai_knk'),
        // Parameterized pgvector extension schema applied uniformly across DDL, writer, search, and rescore (`L1-12`).
        'extension_schema' => env('KNOWKIT_PGVECTOR_EXTENSION_SCHEMA', 'ext'),
        'source_bindings_table' => 'ai.ai_rag_source_bindings',
        'catalog_mounts_table' => 'ai.ai_catalog_mounts',
        // Explicit `KnowKit\Contracts\CatalogMountResolver` SPI binding (`L1-10`): mounts `flexcrm_catalogs.knk_cat` across 2 DBs.
        'catalog_mount_resolver' => \KnowledgeRag\Infrastructure\KnowKit\FlexCrmCatalogMountResolver::class,
        'remote_catalog_connection' => env('KNOWKIT_CATALOG_RO_CONNECTION', 'flexcrm_catalogs_ro'),
        'remote_catalog_schema' => 'knk_cat',
        'pgvector' => [
            'extension_schema' => env('KNOWKIT_PGVECTOR_EXTENSION_SCHEMA', 'ext'),
            'apply_extension_schema_to' => ['ddl', 'writer', 'search', 'rescore'],
            'dimensions' => 1024,
            // Persistent HNSW indexes (`PR-KNK-3`, zero per-query CREATE TEMP TABLE / temp HNSW).
            'standard_type' => 'ext.halfvec(1024)',
            'standard_opclass' => 'ext.halfvec_cosine_ops',
            'large_type' => 'bit(1024)',
            'large_opclass' => 'ext.bit_hamming_ops',
            'large_chunk_threshold' => 500_000,
            'large_rescore_top_k' => 100,
            'hnsw' => [
                'm' => 16,
                'ef_construction' => 64,
                'iterative_scan' => 'relaxed_order',
                'max_scan_tuples' => 20_000,
                'scan_mem_multiplier' => 2,
            ],
            'overfetch_multiplier' => 4,
            'overfetch_cap' => 80,
        ],
    ],

    // Unified Stateless PHP MCP Hub (`knowkit/mcp-bridge`, `PR-KNK-2`, `L1-18`, `L1-19`):
    'mcp_bridge' => [
        // Exact upstream FQCN (`L1-18`: includes `\Server\` namespace segment).
        'server' => \KnowKit\Bridge\Mcp\Server\StatelessMcpServer::class,
        'http_method' => 'POST',
        'get_sse_enabled' => false,
        'forbid_session_id_header' => true,
        'protocol_version' => '2026-07-28',
        'legacy_shim' => '2025-11-25',
        'protocol_versions' => [
            '2026-07-28', // Primary stateless AAIF (`server/discover`, `Mcp-Method`/`Mcp-Name`, MRTR `resultType`, `traceparent`)
            '2025-11-25', // Stateless legacy `initialize` shim (12-month deprecation window, zero `Mcp-Session-Id`)
        ],
        // Revision-by-method routing header matrix (`L1-19`):
        // - `2026-07-28`: `Mcp-Method === body.method` on all POST; `Mcp-Name === body.params.name` strictly on `tools/call`.
        // - `2025-11-25`: legacy shim permits `initialize` without `Mcp-Method` while validating headers if supplied.
        'verify_routing_headers' => true,
        'routing_header_matrix' => [
            '2026-07-28' => [
                'require_mcp_method_on_post' => true,
                'require_mcp_name_on_methods' => ['tools/call'],
                'mismatch_http_status' => 400,
                'mismatch_jsonrpc_code' => -32020,
            ],
            '2025-11-25' => [
                'require_mcp_method_on_post' => false,
                'legacy_initialize_without_mcp_method' => true,
                'require_mcp_name_on_methods' => [],
                'emit_deprecation_headers' => true,
            ],
        ],
        'cache_scope' => 'principal',
        'cache_scopes' => ['global', 'tenant', 'principal', 'none'],
        'mrtr_result_types' => ['complete', 'input_required'],
        'discover_ttl_ms' => 30_000,
        'packman_slot' => 'knowkit.mcp.tools',
        'naming_pattern' => '/^[a-z][a-z0-9]{1,15}\.[a-z][a-z0-9_]{2,47}$/',
        'progressive_discovery' => [
            'pinned_total' => 8, // 3 meta-tools + 5 role-core pinned tools
            'meta_tools' => ['flex.discover_tools', 'flex.describe_tool', 'flex.invoke_deferred'],
            'toolset_mount_max_tools' => 25,
        ],
        'boundary_lint' => [
            'recursive' => true,
            'case_insensitive' => true,
            'forbid_float_numbers' => true,
            'require_additional_properties_false' => true,
            'forbidden_fields' => [
                'tenantId', 'tenant_id',
                'accountId', 'account_id',
                'companyId', 'company_id',
                'actorId', 'actor_id',
                'activeRoleId', 'active_role_id',
                'scope', 'grants',
                'hostScopeHash', 'host_scope_hash',
            ],
        ],
    ],

    // 3-Stage live ACL enforcement (`PR-KNK-4`, `L1-10`, `L2-29`):
    'acl' => [
        // Stage 2 pre-rerank batch filter wrapping `AccessResolver::evaluateMany()` + `PanelAccess::decideMany()`.
        'batch_filter' => \KnowledgeRag\Infrastructure\Acl\FlexCrmBatchAclFilter::class,
        // Stage 3 explicit `KnowKit\Contracts\EvidenceAclChecker` SPI binding invoked by `DiscloseEvidenceTool` JIT (`L1-10`).
        'evidence_acl_checker' => \KnowledgeRag\Infrastructure\Acl\FlexCrmEvidenceAclChecker::class,
        'disclose_jit_recheck' => true,
    ],

    // Explicit SPI binding registry consumed by `KnowledgeRagServiceProvider` (<= 80 LOC, `L1-10`).
    'spi' => [
        \KnowKit\Contracts\CatalogMountResolver::class => \KnowledgeRag\Infrastructure\KnowKit\FlexCrmCatalogMountResolver::class,
        \KnowKit\Contracts\EvidenceAclChecker::class => \KnowledgeRag\Infrastructure\Acl\FlexCrmEvidenceAclChecker::class,
    ],

    // Fair-queued Docling OCR worker bounds (`<= 2` concurrent OCR workers per account):
    'ocr_worker' => [
        'endpoint' => env('KNOWKIT_DOCLING_URL', 'http://knowkit-docling:8090'),
        'max_concurrent_per_account' => (int) env('KNOWKIT_OCR_MAX_CONCURRENT_PER_ACCOUNT', 2),
        'queues' => [
            'fast' => 'rag-ingest-fast', // text / MD / DOCX
            'ocr' => 'rag-ingest-ocr',   // scanned PDFs (<= 100 pages)
            'bulk' => 'rag-ingest-bulk', // > 100 pages
        ],
        'caps' => [
            'max_file_size_bytes' => 20_971_520, // 20 MiB
            'max_num_pages' => 100,
            'images_scale' => 1.0,               // 200 DPI cap
            'worker_rss_limit_mb' => 2048,
        ],
        // Layer 1 anti-prompt-injection: strips white-on-white, zero-alpha, <3pt, off-page text, JS & annotations.
        'phantom_lint_enabled' => true,
    ],
];
