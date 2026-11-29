<?php

declare(strict_types=1);

/**
 * Canonical Dual-Plane Internal Wire RPC configuration (`packages/wire` — shared across all 5 macro-cells
 * in `apps/<cell>/config/flexcrm_wire.php`).
 *
 * Hard Chassis & Distributed-Systems Invariants (`ADR-004`, `S01`..`S05`, `FM-05`..`FM-08`, `I-4`, `I-5`, `L1-25`, `L3-08`, `L3-18`):
 * 1. Signed HMAC-SHA256 `FlexCrm-Context` & `FlexCrm-Context-Sig` (`v1;kid=<id>;sig=<hmac_sha256>`, mapped to decoded `signature_hmac_sha256`):
 *    - Frozen `FlexCrm-Context` claims: `{account_id, incarnation, company_id, company_mode, actor_id, active_role_id,
 *      active_role_slug, role_revision, policy_epoch, access_epoch, org_epoch, issuer_cell, audience_cell,
 *      issued_at_unix_ms, nonce, hop_count}` (`company_id`, `active_role_id`, `active_role_slug` required non-null
 *      whenever `audience_cell !== 'control-plane'`).
 *    - Verified strictly with `hash_equals()`, max clock skew `<= 30s`, dual-`kid` rollover loaded from
 *      directory-mounted `/run/secrets/<cell>/wire:ro` (inode rotation verified by `prod-doctor`).
 *    - Canonical signing string:
 *      `v1\n{METHOD}\n{PATH}\n{FlexCrm-Context}\n{Idempotency-Key}\n{jcs-sha256-v1:<64hex>}\n{FlexCrm-Deadline-Remaining-Ms}`.
 * 2. Strict RFC 8785 JCS (`jcs-sha256-v1:<64hex>`, stored in `varchar(96)`):
 *    - Streaming JSON lexer rejects duplicate object keys (`400 Bad Request`), lone UTF-16 surrogates, and
 *      non-finite numbers BEFORE `json_decode()`, sorting object keys by UTF-16BE code units.
 * 3. Monotonic `hrtime(true)` Deadline Budgets (`150ms` Reserve Law — `L3-18`):
 *    - `connect = 500ms`, `default = 2000ms`, `sensitive = 8000ms`; outbound hops deduct `50ms` overhead
 *      (`FlexCrm-Deadline-Remaining-Ms = min(classBudget, remaining - 50ms)`).
 *    - Caller admission floor = **`201ms`** (`201 - 50 = 151ms` forwarded, strictly `> 150ms` reserve);
 *      receiver fail-fast floor = **`151ms`** (rejects `<= 150ms` with `504 deadline_exceeded`);
 *      admitted requests pin `SET LOCAL statement_timeout = budget - 150ms` (`>= 1ms`, never `0`).
 *    - Maximum synchronous hop depth `k <= 2` across the 5 macro-cells (`I-1`).
 * 4. Non-Blocking `pg_try_advisory_xact_lock` (Seed `6051`) -> `409 command_in_progress`:
 *    - Transaction-scoped `pg_try_advisory_xact_lock(hashtextextended(lock_key, 6051))` (NEVER session
 *      `pg_advisory_lock` — PgBouncer-safe `I-6`). Plane 2 locks isolate per DB via PG `MyDatabaseId`;
 *      Plane 1 `flexcrm_control.integration.cp_wire_commands` embeds `account_id` in `lock_key`.
 *    - Contention returns immediately with HTTP `409 command_in_progress` (`Retry-After: 1`, unpersisted, 0 client retries).
 * 5. PHP 8.6 Persistent cURL Share & Zero TX I/O:
 *    - `WireClient::call()` is marked `#[\NoDiscard]` (`W5`), enforces `refuseInsideTransaction()` (`wire.in_transaction`, `I-4`),
 *      and pools connections via `curl_share_init_persistent([CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_CONNECT])` —
 *      NEVER `CURL_LOCK_DATA_COOKIE` (prevents cross-tenant cookie bleed).
 * 6. Pre-TX AzGuard + `access.acc_epoch_fence`:
 *    - `observeReplay()` & `prepareCommand()` (`AzGuard::authorize()`) run at `DB::transactionLevel() === 0`;
 *      Tx1 validates `access.acc_epoch_fence` (`< 0.2ms`), rolling back with 1 Tx0 retry on drift (`409 wire.policy_epoch_changed`).
 * 7. W3C Trace Context: Propagates `traceparent` (+ optional `tracestate`) across every Wire RPC and outbox envelope.
 */
return [
    'cell_id' => env('FLEXCRM_CELL', 'crm-core'),

    'protocol' => [
        'version' => 'v1',
        'max_sync_hops' => 2,
        'refuse_inside_transaction' => true, // Throws `wire.in_transaction` if `DB::transactionLevel() > 0`
        'require_nodiscard_receipt' => true, // Enforced statically by PHPStan 2.3 `W5`
    ],

    // HMAC-SHA256 signing over `FlexCrm-Context` + canonical request lines (dual-`kid` rotation via dir-mount).
    'auth' => [
        'algorithm' => 'hmac-sha256',
        'context_header' => 'FlexCrm-Context',
        'signature_header' => 'FlexCrm-Context-Sig',
        'decoded_signature_property' => 'signature_hmac_sha256',
        'idempotency_header' => 'Idempotency-Key',
        'content_digest_header' => 'X-FlexCrm-Content-Digest',
        'deadline_header' => 'FlexCrm-Deadline-Remaining-Ms',
        'signature_format' => 'v1;kid=%s;sig=%s',
        'required_context_claims' => [
            'account_id',
            'incarnation',
            'company_id',
            'company_mode',
            'actor_id',
            'active_role_id',
            'active_role_slug',
            'role_revision',
            'policy_epoch',
            'access_epoch',
            'org_epoch',
            'issuer_cell',
            'audience_cell',
            'issued_at_unix_ms',
            'nonce',
            'hop_count',
        ],
        'non_null_domain_claims_when_audience_not_control_plane' => [
            'company_id',
            'active_role_id',
            'active_role_slug',
        ],
        'max_clock_skew_seconds' => (int) env('WIRE_MAX_CLOCK_SKEW_SECONDS', 30),
        'secrets_dir' => env('WIRE_SECRETS_DIR', '/run/secrets/' . env('FLEXCRM_CELL', 'crm-core') . '/wire'),
        'active_key_id' => env('WIRE_ACTIVE_KID', 'wire-k1'),
        'previous_key_ids' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('WIRE_PREVIOUS_KIDS', '')),
        ))),
    ],

    // Strict RFC 8785 JCS canonicalization (`jcs-sha256-v1:<64hex>`, `varchar(96)`).
    'jcs' => [
        'prefix' => 'jcs-sha256-v1:',
        'column_max_length' => 96,
        'reject_duplicate_keys' => true, // Streaming lexer rejects duplicate JSON keys with HTTP 400 BEFORE `json_decode()`
        'reject_lone_surrogates' => true,
        'reject_non_finite_numbers' => true,
        'key_sort' => 'utf16be',
    ],

    // Monotonic `hrtime(true)` deadline budgets (milliseconds; `150ms` SQL reserve law).
    'deadlines' => [
        'clock' => 'hrtime_monotonic',
        'connect_ms' => (int) env('WIRE_CONNECT_TIMEOUT_MS', 500),
        'default_ms' => (int) env('WIRE_DEFAULT_BUDGET_MS', 2000),
        'sensitive_ms' => (int) env('WIRE_SENSITIVE_BUDGET_MS', 8000),
        'outbound_hop_overhead_ms' => 50,
        'caller_admission_floor_ms' => 201,   // 201 - 50 = 151ms forwarded > 150ms reserve
        'receiver_fail_fast_floor_ms' => 151, // Rejects <= 150ms with HTTP 504 deadline_exceeded
        'statement_timeout_margin_ms' => 150, // SET LOCAL statement_timeout = budget - 150 >= 1ms
    ],

    // Non-blocking transaction-scoped advisory lock (`pg_try_advisory_xact_lock`, seed `6051`, seed `0` banned).
    'idempotency' => [
        'advisory_lock_mode' => 'pg_try_advisory_xact_lock',
        'advisory_lock_seed' => 6051, // Registry: 6051=wire_idempotency, 6052=crm_relations, 6053=org_tree_move
        'embed_account_id_in_control_plane_lock' => true,
        'conflict_http_status' => 409,
        'conflict_error_code' => 'command_in_progress',
        'conflict_retry_after_seconds' => 1,
        'client_auto_retry_on_409' => false,
        'persist_409_response' => false,
        'epoch_fence_table' => 'access.acc_epoch_fence',
        'epoch_drift_max_retries' => 1,
    ],

    // PHP 8.6 persistent cURL share handle (`curl_share_init_persistent([CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_CONNECT])`).
    'transport' => [
        'curl_share_persistent' => true,
        // Mapped to `[CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_CONNECT]`; `CURL_LOCK_DATA_COOKIE` is permanently forbidden.
        'curl_share_lock_data' => ['dns', 'connect'],
        'forbid_cookie_sharing' => true,
        'follow_redirects' => false,
        'tls_verify_peer' => true,
    ],

    // W3C Trace Context propagation across Wire RPCs and outbox events.
    'tracing' => [
        'standard' => 'w3c-trace-context',
        'traceparent_header' => 'traceparent',
        'tracestate_header' => 'tracestate',
        'require_traceparent' => true,
    ],

    // Internal endpoints for the 5 FlexCRM macro-cells (`apps/*`).
    'cells' => [
        'control-plane' => ['base_url' => env('WIRE_CONTROL_PLANE_URL', 'http://control-plane-http:8080')],
        'crm-core' => ['base_url' => env('WIRE_CRM_CORE_URL', 'http://crm-core-http:8080')],
        'office-files' => ['base_url' => env('WIRE_OFFICE_FILES_URL', 'http://office-files-http:8080')],
        'comms-social' => ['base_url' => env('WIRE_COMMS_SOCIAL_URL', 'http://comms-social-http:8080')],
        'ai-gateway' => ['base_url' => env('WIRE_AI_GATEWAY_URL', 'http://ai-gateway-http:8080')],
    ],
];
