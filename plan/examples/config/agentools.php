<?php

declare(strict_types=1);

/**
 * Canonical `agentools/platform-laravel` (`PR-AGT-1..4`, Laravel `^13.44`, PHP `^8.6`)
 * configuration for `apps/ai-gateway/config/agentools.php`.
 *
 * Architectural Contracts (`ADR-054`..`ADR-057`, `ADR-059`, `ADR-060`, `P0.5`):
 * 1. Isolated Tenant Schema `ai_agt`:
 *    - All `agentools-postgres` tables (`agentools_events`, `confirmation_previews`, `confirmation_proofs`,
 *      `confirmation_consumed_tokens`, `action_submissions`, `source_fences`, `source_invalidation_receipts`,
 *      `source_tombstones`, `payload_refs`, `outbox`, `inbox`) live in tenant DB `acc_<hex>` schema `ai_agt`
 *      (`ENABLE + FORCE RLS`), physically separated from `ai_knk` (zero `outbox`/`inbox` table clash) and
 *      from host overlays in schema `ai`.
 *    - `AgenToolsServiceProvider` requires explicit scoped `HostBindings` registered in `AgentRuntimeServiceProvider`
 *      (zero auto-discovery, zero `Host/EducationApi.php` residue).
 * 2. Transports & Prompt Caching:
 *    - `OpenAiCompatibleTransport` (`PR-AGT-3`) routes to internal `AgentHub` Rust sidecar (PAMWS, `Idempotency-Key`,
 *      W3C `traceparent`, hardened `bwrap --unshare-all --new-session`) and RF self-hosted OpenAI-compatible LLMs.
 *    - Native `Anthropic\Transport` is preserved strictly for Claude Prompt Caching (`BP1..BP4`; never place
 *      `cache_control` on `defer_loading: true` tools).
 *    - LLM SSE streams NEVER pass through `Proxyma` (`ADR-060`).
 * 3. 2-Phase HITL `ConfirmationGate` (`#24`, `#27`, TTL `300s`):
 *    - `at1:` caller idempotency key (`^at1:[A-Za-z0-9_-]{8,128}$`) + RFC 8785 JCS arguments fingerprint
 *      (`^sha-256:[0-9a-f]{64}$`, zero float, UTF-16BE sort) stored in distinct columns.
 *    - Channels `['ui', 'voice', 'api', 'mcp']` (`PR-AGT-4`), hard DB `CHECK (expires_at <= created_at + INTERVAL '300 seconds')`,
 *      cross-user approval runs strictly under `InitiatorActiveRole ∩ ApproverActiveRole ∩ AgentRole ∩ Tariff ∩ ResourceACL`
 *      (requiring `ai.hitl.approve_delegated`), commit lock via `pg_try_advisory_xact_lock` -> `409 command_in_progress`,
 *      24h replay cache (`{replayed: true}`).
 * 4. Mandatory 152-FZ `ai.ai_pii_map` Masking Gateway (RKN Order #140, `ADR-056`):
 *    - Non-bypassable decorator on `LlmPort`; mapping table resides strictly inside RF tenant DB `acc_<hex>`
 *      (`ENABLE + FORCE RLS`, AES-256-GCM+AAD, 30d default / 90d hard CHECK max TTL).
 *    - 48B placeholder `[[PII:<TYPE>:<SLOT>(:<CASE>)?]]` with `StreamingPiiDemasker` FSM + 3-stage detection
 *      (`morphos` CRM seeding + deterministic INN-12/SNILS/passport/PAN checksums + offline RF `Natasha`/`slovnet`/`pymorphy3`).
 * 5. `DisclosurePolicy` + 4-Layer Anti-Prompt-Injection:
 *    - `Phase::ContextData` carries `IntegrityLevel` (`T_SYSTEM ⊑ T_USER_DIRECT ⊑ U_INTERNAL_CONTENT ⊑ U_EXTERNAL_UNTRUSTED`)
 *      driving FIDES taint latch (`ai.ai_taint_sessions`), `DisclosureMode::Buffered` on sensitive streams, and
 *      EchoLeak Layer-4 output sanitizer (strips inline/ref Markdown images and arbitrary query URLs).
 */
return [
    'database' => [
        'connection' => env('AGENTOOLS_DB_CONNECTION', 'tenant'),
        'schema' => env('AGENTOOLS_DB_SCHEMA', 'ai_agt'),
        'host_overlay_schema' => 'ai',
    ],

    // Model transports (`PR-AGT-3`): AgentHub OpenAI-compatible + native Anthropic for Prompt Caching.
    'transports' => [
        'default' => env('AGENTOOLS_TRANSPORT', 'agenthub'),
        'drivers' => [
            'agenthub' => [
                'class' => \AgenToolsPlatform\ModelAdapter\OpenAiCompatible\OpenAiCompatibleTransport::class,
                'base_url' => env('AGENTHUB_BASE_URL', 'http://agent-hub:8080/v1'),
                // Internal-only sidecar bearer credential (`sk-agenthub-<key>.<secret>` from `/run/secrets/ai-gateway`).
                'api_key_file' => env('AGENTHUB_API_KEY_FILE', '/run/secrets/ai-gateway/agenthub_api_key'),
                'connect_timeout_ms' => 500,
                'request_timeout_ms' => 120_000,
                'propagate_idempotency_key' => true,
                'propagate_traceparent' => true,
                'reconcile_job_endpoint' => '/v1/jobs/by-idempotency/{key}',
                'use_proxyma' => false, // HARD INVARIANT: LLM SSE NEVER routes through Proxyma!
            ],
            'rf_local' => [
                'class' => \AgenToolsPlatform\ModelAdapter\OpenAiCompatible\OpenAiCompatibleTransport::class,
                'base_url' => env('RF_LLM_BASE_URL', 'http://agent-hub:8080/v1'),
                'api_key_file' => env('RF_LLM_API_KEY_FILE', '/run/secrets/ai-gateway/rf_llm_api_key'),
                'connect_timeout_ms' => 500,
                'request_timeout_ms' => 120_000,
                'propagate_idempotency_key' => true,
                'propagate_traceparent' => true,
                'use_proxyma' => false,
            ],
            'anthropic_native' => [
                // Native Anthropic transport required so `cache_control` breakpoints (`BP1..BP4`) are never stripped.
                'class' => \AgenToolsPlatform\ModelAdapter\Anthropic\Transport::class,
                'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
                'api_key_file' => env('ANTHROPIC_API_KEY_FILE', '/run/secrets/ai-gateway/anthropic_api_key'),
                'prompt_cache_enabled' => true,
                'forbid_cache_control_on_deferred_tools' => true,
                'use_proxyma' => false,
            ],
        ],
    ],

    // 2-Phase HITL `ConfirmationGate` (`#24`, `#27`, `PR-AGT-4`):
    'confirmation_gate' => [
        'enabled' => true,
        'ttl_seconds' => 300, // Hard DB CHECK: `expires_at <= created_at + INTERVAL '300 seconds'`
        'replay_ttl_seconds' => 86_400, // 24h cached commit replay (`{replayed: true}`)
        'allowed_channels' => ['ui', 'voice', 'api', 'mcp'],
        'idempotency_key_pattern' => '/^at1:[A-Za-z0-9_-]{8,128}$/',
        'args_fingerprint_algorithm' => 'rfc8785-jcs-sha256',
        'args_fingerprint_pattern' => '/^sha-256:[0-9a-f]{64}$/',
        'overlay_table' => 'ai.ai_hitl_approval_overlays',
        'require_delegated_capability_for_cross_user' => 'ai.hitl.approve_delegated',
        'cross_user_intersection_mode' => 'initiator_and_approver', // Never escalate to approver role
        'advisory_xact_lock_busy_http_status' => 409,
        'advisory_xact_lock_busy_error_code' => 'command_in_progress',
        'occ_drift_http_status' => 409,
        'occ_drift_error_code' => 'occ_version_drift',
    ],

    // Mandatory 152-FZ `ai.ai_pii_map` Masking Gateway (RKN Order #140, `ADR-056`):
    'pii_gateway' => [
        'enabled' => true, // Fail-closed non-bypassable decorator on `LlmPort`
        'table' => 'ai.ai_pii_map', // Strictly inside RF tenant DB `acc_<hex>` (`ENABLE + FORCE RLS`)
        'cipher' => 'aes-256-gcm',
        'default_ttl_days' => 30,
        'max_ttl_days' => 90, // Enforced by PG CHECK
        'placeholder_max_bytes' => 48,
        'placeholder_pattern' => '/^\[\[PII:[A-Z_]{2,16}:[a-z][0-9]{3,6}(?::[a-z]{3,5})?\]\]$/',
        'default_egress_mode' => env('AI_PII_EGRESS_MODE', 'rf_local_only'), // rf_local_only | masked_egress
        'detectors' => [
            'crm_org_morphos_seeding' => true,
            'deterministic_ru_checksums' => true, // INN-12 (FL/IP), SNILS, RF passport, PAN, FL bank accounts
            'offline_rf_ner_endpoint' => env('AI_RF_NER_URL', 'http://knowkit-docling:8091/ner'), // Natasha/slovnet/pymorphy3, 0 egress
        ],
        'scrub_otel_and_monolog' => true,
    ],

    // `DisclosurePolicy` + FIDES Information-Flow Control & EchoLeak Layer-4 Sanitizer (`ADR-056`):
    'disclosure_policy' => [
        'policy_class' => \AgentRuntime\Infrastructure\Security\FlexCrmDisclosurePolicy::class,
        'sensitive_mode' => 'buffered', // Matches real `DisclosurePolicy`: `$sensitive && $mode !== DisclosureMode::Buffered`
        'taint_table' => 'ai.ai_taint_sessions',
        'context_data_integrity_metadata' => true, // `PR-AGT-4` `IntegrityLevel` on `Phase::ContextData`
        'nonce_xml_envelope' => true,
        'echoleak_sanitizer' => [
            'strip_markdown_images' => true,
            'strip_external_query_urls' => true,
            'strip_html_media_tags' => true,
            'allow_internal_artifact_ref_v2' => true,
        ],
        'pin_external_mcp_jcs_sha256' => true,
    ],

    // Bounded CSPRNG async run delegations (`ai.v_ai_run_delegations`, `ADR-057`):
    'run_delegations' => [
        'table' => 'ai.v_ai_run_delegations',
        'secret_bytes' => 32, // Strictly `random_bytes(32)` — NEVER `uuidv7()`!
        'max_ttl_seconds' => 900,
        'max_uses' => 16,
        'auto_renew_on_expiry' => false, // Transitions to `waiting_user_reauth_delegation` via Reverb / `ai.ai_stream_events`
    ],

    // ControLLM Wire v2 double-spend CAS guard (`ADR-059`):
    'metering' => [
        'dispatch_guards_table' => 'ai.ai_llm_dispatch_guards',
        'require_replayed_false' => true, // Abort immediately if `authorize_dispatch` returns `replayed === true`
        'receipt_store_dir' => env('CONTROLLM_RECEIPT_DIR', '/var/run/flexcrm-ai-receipts'),
        'stream_events_table' => 'ai.ai_stream_events',
    ],
];
