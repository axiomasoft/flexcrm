<?php

declare(strict_types=1);

return [
    // Native `axiomasoft/tariffler` (`packages/core/config/tariffler.php`) keys:
    // Strictly bound to `'control_plane'` connection (never `'central'`), zero vendor migrations (`S21`).
    'connection' => 'control_plane',
    'schema' => 'entitlements',
    'auto_load_migrations' => false,
    'lock_timeout_ms' => 2000,
    'retry' => [
        'max_attempts' => (int) env('TARIFFLER_RETRY_MAX_ATTEMPTS', 3),
        'backoff_ms' => (int) env('TARIFFLER_RETRY_BACKOFF_MS', 25),
    ],
    'digest_version' => 1,
    'authority' => [
        'verifier' => \FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmTarifflerAuthorityVerifier::class,
        'coverage_contributor' => \FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmTarifflerCoverageContributor::class,
        'feature_evaluator' => \FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmTarifflerFeatureEvaluator::class,
        'max_staleness_seconds' => 60,
        'require_proof_for_read' => true,
    ],

    // Canonical UUIDv7 identifier of the FlexCRM Tariffler space (`trf_spaces.id UUID`).
    'space_id' => env('TARIFFLER_SPACE_ID', '01940000-0000-7000-8000-000000000001'),
    'space_slug' => env('TARIFFLER_SPACE_SLUG', 'flexcrm_saas'),

    // BillableFeed V2 reader/writer mode and fail-closed recipient allowlist (`Q11`, `Q13`).
    'billable_feed_reader' => env('TARIFFLER_BILLABLE_FEED_READER', 'v2'),
    'billable_feed_ack' => env('TARIFFLER_BILLABLE_FEED_ACK', 'v2'),
    'billable_feed_ack_v2_stopped' => (bool) env('TARIFFLER_BILLABLE_FEED_ACK_V2_STOPPED', false),
    'billable_feed_allowed_installations' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('TARIFFLER_BILLABLE_FEED_ALLOWED_INSTALLATIONS', ''))),
        static fn (string $value): bool => $value !== '',
    )),

    // S21 invariant mirror (authoritative toggle lives in `config/packman.php` -> `packman.schema.auto_load_migrations = false`).
    'migrations' => [
        'auto_load_guard_key' => 'packman.schema.auto_load_migrations',
        'auto_load_migrations' => false,
    ],

    // Modular Tariff Catalog v2 (`ADR-N20`, `CF-12`).
    'catalog' => [
        'schema_version' => '2.0',
        'manifest_path' => 'architecture/catalogs/tariff-catalog.v2.json',
        'base_slot' => 'plan:base',
        'default_edition' => 'standard',
        'default_funding_mode' => env('TARIFFLER_DEFAULT_FUNDING_MODE', 'pre_billing_stub'),
        'allowed_funding_modes' => ['pre_billing_stub', 'billium_ar'],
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

    // PureEdDSA Ed25519 EntitlementSnapshot v2 (< 16 KiB, zero user lists, ADR-N39 `seat_custody:v2` proofs).
    'snapshot_signer' => [
        'algorithm' => 'Ed25519',
        'canonicalization' => 'rfc8785-jcs',
        'envelope_schema' => 'entitlement.snapshot.v2',
        'max_size_bytes' => 16384,
        'custody_proof_version' => 'seat_custody:v2',
        // Directory-mounted secrets (`/run/secrets/central/tariffler-ed25519:ro`) for atomic key rotation (>= 7d overlap).
        'keys_dir' => env('TARIFFLER_ED25519_KEYS_DIR', '/run/secrets/central/tariffler-ed25519'),
        'active_key_id' => env('TARIFFLER_ED25519_ACTIVE_KID', 'flexcrm:ed25519:2026-12:entitlements-primary'),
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

    // Modular slot priorities and 14-day over-quota downgrade policy (`ADR-N20`, `ADR-N23`, `ADR-N39`).
    'billing_routes' => [],

    'slots' => [
        'defaults' => [
            'base_plan' => [
                'slot' => 'plan:base',
                'priority' => 100,
                'default_edition' => 'standard',
                'default_funding_mode' => env('TARIFFLER_DEFAULT_FUNDING_MODE', 'pre_billing_stub'),
                'allowed_funding_modes' => ['pre_billing_stub', 'billium_ar'],
            ],
            'app' => [
                'priority' => 200,
                'slots' => [
                    'app:construction' => ['licensing_mode' => 'per_seat_subset', 'seat_dependency' => 'requires_base_seat'],
                    'app:construction_external' => ['licensing_mode' => 'per_seat_standalone', 'seat_dependency' => 'standalone_external_allowed'],
                    'app:accounting' => ['licensing_mode' => 'hybrid_base_plus_seats', 'seat_dependency' => 'requires_base_seat', 'availability_status' => 'reserved_seam'],
                    'app:hospitality' => ['licensing_mode' => 'per_seat_subset', 'seat_dependency' => 'requires_base_seat'],
                    'app:clinics' => ['licensing_mode' => 'per_seat_subset', 'seat_dependency' => 'requires_base_seat'],
                    'app:logistics' => ['licensing_mode' => 'per_seat_subset', 'seat_dependency' => 'requires_base_seat'],
                ],
            ],
            'addon' => [
                'priority' => 300,
                'slots' => [
                    'addon:collab',
                    'addon:sheets',
                    'addon:storage_10gb',
                    'addon:extra_company',
                    'addon:implementation_support',
                ],
            ],
            'pack' => [
                'priority' => 350,
                'slots' => [
                    'pack:ai_credits_1m',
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
            'notification_days' => [0, 7, 11, 13, 14],
            'resolution_action' => 'tariffs_resolve_over_quota_seats',
            'pool_states' => ['active', 'grace_over_quota', 'over_quota_enforced', 'suspended_unpaid'],
            'excess_seat_status' => 'read_only_excess',
            'lease_ttl_seconds' => 30,
        ],
    ],

    // Pre-PSP Refund Freeze & billable feed grace window.
    'refund_freeze' => [
        'table' => 'entitlements.trf_grant_freezes',
        'billable_feed_completeness_grace_seconds' => 900,
    ],
];
