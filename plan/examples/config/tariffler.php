<?php

declare(strict_types=1);

/**
 * Canonical `axiomasoft/tariffler` (`0.1.0`) configuration for `apps/control-plane/config/tariffler.php`.
 *
 * Placement & Governance (`ADR-020`, `ADR-021`, `ADR-025`, `ADR-063`, `P0.1`, `L2-28`, `L2-40`, `L3-15`, `L3-16`):
 * 1. All 37 real `trf_*` tables (core: 10, quotas: 26, sponsorship: 1) + host tables
 *    (`cp_signing_keys`, `cp_entitlement_epoch_heads`, `cp_entitlement_snapshots`, `trf_grant_freezes`,
 *    `cp_vertical_catalog`, `cp_entitlement_outbox`) live strictly in `flexcrm_control` schema `entitlements`
 *    (0 tables in `public`).
 * 2. S21 Migration Discipline: `config/packman.php` forces `packman.schema.auto_load_migrations = false`
 *    in `RuntimeServiceProvider::register()` + `$app->booting(...)`. Upstream `P0.1` `PR-0` guards
 *    `$this->loadMigrationsFrom(...)` in `TarifflerServiceProvider`, `QuotasServiceProvider`, and
 *    `SponsorshipServiceProvider` so `app('migrator')->paths()` contains 0 vendor paths.
 * 3. `SignedSnapshotExporter` (`PR-8`) signs canonical flat RFC 8785 JCS `entitlement.snapshot.v1` payloads
 *    with PureEdDSA Ed25519 (RFC 8032):
 *    - Unlimited capacity in all FlexCRM catalogs, snapshots, and provisioning commands uses **`null`**
 *      (zero negative sentinels!), mapping 1:1 to Tariffler's **`RuleState::Unlimited`** with `CoverageDecision::$limitMinor = null`
 *      (`L2-28`). Finite limits (`RuleState::Limited`) encode exact non-negative decimal strings (`NUMERIC(38,0)`, 0 floats);
 *      `RuleState::Denied` and `RuleState::Enabled` remain distinct.
 *    - Redis 7 (`noeviction`) soft TTL = `300s` (`expires_at`, also write fail-closed ceiling -> `503`) + instant `policy_epoch` Pub/Sub invalidation.
 *    - Tenant L3 fallback (`org.org_entitlement_cache`): write fail-closed ceiling `expires_at = 300s` (`write_stale_seconds = 300` -> `503`),
 *      read survival ceiling `read_stale_until = 900s` (15m hard ceiling matching `access/01` & `flows/02`, with `X-Entitlement-Cache-State: stale` -> `503`),
 *      signature verification failure -> `403 entitlement_unverifiable` (`L3-16`). Same-epoch renewal accepted
 *      strictly for identical signed `policy_digest` with newer `issued_at`.
 *    - Feature blocked => `403 tariff_feature_disabled` (`exemptsSuperAdmin: false`);
 *      Class C entity/quota caps (`crm.deals.max`, `crm.contacts.max`, `crm.pipelines.max`, etc.) => **`402 quota_exceeded`** (`L2-40`);
 *      Burst limit => `429 rate_limit_exceeded`.
 * 4. Orthogonal Priority Slots: `plan` (100), `app:*` (200), `addon:*` (300), `trf_overrides` (1000).
 * 5. `E2E-14` Pre-PSP Refund Freeze (`PR-9`): `trf_grant_freezes` locks refunded credit slices under
 *    D6 8-level total physical lock order before calling external PSPs; grant replacement is serialized
 *    per grant / migrates live holds atomically under the grant lock (`L3-02`).
 */
return [
    // Native `axiomasoft/tariffler` (`packages/core/config/tariffler.php`) keys:
    'connection' => env('TARIFFLER_CONNECTION', 'central'),
    'schema' => env('TARIFFLER_SCHEMA', 'entitlements'),
    'lock_timeout_ms' => (int) env('TARIFFLER_LOCK_TIMEOUT_MS', 2000),
    'retry' => [
        'max_attempts' => (int) env('TARIFFLER_RETRY_MAX_ATTEMPTS', 3),
        'backoff_ms' => (int) env('TARIFFLER_RETRY_BACKOFF_MS', 25),
    ],
    'digest_version' => 1,
    'authority' => [
        'verifier' => \Entitlements\Infrastructure\Tariffler\FlexCrmAuthorityVerifier::class,
        'max_staleness_seconds' => (int) env('TARIFFLER_AUTHORITY_MAX_STALENESS_SECONDS', 60),
        'require_proof_for_read' => true,
    ],

    // Canonical UUIDv7 identifier of the FlexCRM Tariffler space (`trf_spaces.id UUID`).
    'space_id' => env('TARIFFLER_SPACE_ID', '01940000-0000-7000-8000-000000000001'),
    'space_slug' => env('TARIFFLER_SPACE_SLUG', 'flexcrm_saas'),

    // S21 invariant mirror (authoritative toggle lives in `config/packman.php` -> `packman.schema.auto_load_migrations = false`).
    'migrations' => [
        'auto_load_guard_key' => 'packman.schema.auto_load_migrations',
        'auto_load_migrations' => false,
    ],

    // Limit encoding & error taxonomy parity (`L2-28`, `L2-40`):
    // - `null` maps directly to `Tariffler\Core\Enums\RuleState::Unlimited` (`CoverageDecision::$limitMinor = null`).
    // - Non-negative decimal strings map to `RuleState::Limited` (zero negative sentinels, zero JSON floats).
    'limits' => [
        'unlimited_representation' => null,
        'unlimited_rule_state' => 'RuleState::Unlimited',
        'limited_rule_state' => 'RuleState::Limited',
        'forbid_negative_sentinel' => true,
        'class_c_denial_http_status' => 402,
        'class_c_denial_error_code' => 'quota_exceeded',
        'feature_denial_http_status' => 403,
        'feature_denial_error_code' => 'tariff_feature_disabled',
        'rate_denial_http_status' => 429,
        'rate_denial_error_code' => 'rate_limit_exceeded',
    ],

    // Upstream PR-8 (`SignedSnapshotExporter`): PureEdDSA Ed25519 snapshot signer & 3-tier distribution policy (`L3-09`, `L3-16`).
    'snapshot_signer' => [
        'algorithm' => 'Ed25519',
        'canonicalization' => 'rfc8785-jcs',
        'envelope_schema' => 'entitlement.snapshot.v1',
        // Directory-mounted secrets (`/run/secrets/control-plane/tariffler-ed25519:ro`) for atomic key rotation (>= 7d overlap).
        'keys_dir' => env('TARIFFLER_ED25519_KEYS_DIR', '/run/secrets/control-plane/tariffler-ed25519'),
        'active_key_id' => env('TARIFFLER_ED25519_ACTIVE_KID', 'trf-ed25519-2026-01'),
        'redis_store' => 'central',
        'redis_ttl_seconds' => (int) env('TARIFFLER_SNAPSHOT_REDIS_TTL_SECONDS', 300),
        'write_stale_seconds' => (int) env('TARIFFLER_SNAPSHOT_WRITE_STALE_SECONDS', 300),
        'read_stale_until_seconds' => (int) env('TARIFFLER_SNAPSHOT_READ_STALE_SECONDS', 900),
        'allow_same_epoch_identical_content_renewal' => true,
        'policy_epoch_channel' => 'entitlements.policy_epoch.bumped',
        'stale_http_status' => 503,
        'stale_error_code' => 'entitlement_snapshot_stale',
        'unverifiable_http_status' => 403,
        'unverifiable_error_code' => 'entitlement_unverifiable',
    ],

    // Orthogonal priority slots (composition without O(2^N) SKU explosion).
    'slots' => [
        'defaults' => [
            'plan' => [
                'priority' => 100,
                'default_plan_code' => 'solo',
                'allowed_codes' => ['solo', 'smb_pro', 'enterprise'],
                // Unified funding mode enum (`L3-15`): `'pre_billing_stub'` (M1/provision-sim) | `'billium_ar'` (M2/live).
                'default_funding_mode' => env('TARIFFLER_DEFAULT_FUNDING_MODE', 'pre_billing_stub'),
                'allowed_funding_modes' => ['pre_billing_stub', 'billium_ar'],
            ],
            'app' => [
                'priority' => 200,
                'slots' => [
                    'app:construction' => ['feature_prefix' => 'vert.construction.*'],
                    'app:tenant_commerce' => ['feature_prefix' => 'commerce.*'],
                    'app:attendance' => ['feature_prefix' => 'attendance.*'],
                ],
            ],
            'addon' => [
                'priority' => 300,
                'slots' => [
                    'addon:ai_pack',
                    'addon:storage',
                    'addon:seats_extra',
                    'addon:compliance_archive',
                ],
            ],
            'overrides' => [
                'priority' => 1000,
                'modes' => ['local_block', 'narrow_limit', 'replace_rule'],
            ],
        ],
        'over_quota' => [
            'grace_days' => 14,
            'delete_customer_data' => false,
            'grace_states' => ['none', 'grace_over_quota', 'restricted'],
            'freeze_states' => ['read_only_over_quota', 'frozen_over_quota'],
        ],
    ],

    // Upstream PR-9 (`P0.1`): Pre-PSP Refund Freeze (`E2E-14`) & D6 8-level physical lock order.
    'refund_freeze' => [
        'table' => 'entitlements.trf_grant_freezes',
        'billable_feed_completeness_grace_seconds' => 900, // 15m window before Ed25519 `metering.usage.window_closed` (`L3-36`)
    ],
];
