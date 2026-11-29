<?php

declare(strict_types=1);

use AzGuard\Storage\Models\Permission;
use AzGuard\Storage\Models\PermissionGrant;
use AzGuard\Storage\Models\RoleGrant;

/**
 * Canonical `axiomasoft/azguard` (`AzGuard\*` namespace) configuration for Plane 2 FlexCRM cells
 * (`apps/crm-core/config/azguard.php` primary; mirrored read-only panel wiring in sibling Plane 2 cells).
 *
 * Verified against `AzGuard\Configuration\AzGuardOptions::ROOT_KEYS` & published `config.schema.json`
 * (`ADR-019`, `ADR-022`, `ADR-023`, `P0.3`, `L1-13`, `L1-37`, `L2-04`, `L2-05`, `L2-29`, `L4-32`):
 *   ['panels', 'storages', 'ids', 'sources', 'defaults', 'gate', 'schedule',
 *    'catalog', 'discovery', 'decision_sets', 'cache'] (+ optional 'scaffold').
 *
 * Upstream P0.3 PR Dependencies & Verified Real-SPI Laws:
 * 1. `PR-A1` (`cache.salt_provider` — `L1-13`, `L1-37`): `P0.3` registers `cache.salt_provider` in BOTH
 *    `packages/core/resources/schemas/config.schema.json` AND `AzGuardOptions.php` so this closed host config
 *    validates cleanly at boot. Injects `ActiveRoleCacheKeySaltProvider` (`CacheKeySaltProvider`) mixing
 *    `(account_id, company_id, principal_type, principal_id, active_role_id, role_revision, policy_epoch,
 *    access_epoch, org_scope_epoch, agent_id, tool_allowlist_hash)` into `PermissionSetCache::key()`
 *    (`PermissionSetCache.php:77-92`) so switching `company_admin -> accountant` never poisons cached grants.
 * 2. `PR-A2` (`storages.default.connection_resolver` & `storages.default.transaction_initializer` — `L1-13`, `L2-04`, `L2-05`):
 *    `P0.3` registers BOTH `storages.*.connection_resolver` (`AzGuard\Storage\Contracts\ConnectionResolverInterface`) AND
 *    `storages.*.transaction_initializer` (`AzGuard\Storage\Contracts\TransactionContextInitializer`) in BOTH
 *    `packages/core/resources/schemas/config.schema.json` AND `AzGuardOptions.php` (closed storage schema).
 *    `TenantDynamicConnectionResolver` resolves the active `acc_<hex>` connection dynamically at Tx0, and
 *    `FlexCrmTransactionContextInitializer` initializes the verified 6-GUC RLS context inside AzGuard's joint
 *    host/authority transaction root before first protected table access.
 * 3. `PR-A3`: compiles `AccessPredicate::in()` to PG 19 `= ANY($1::uuid[])` in `PredicateCompiler`.
 * 4. Panel provider `FlexCrmAccessPanelProvider` registers real `AzGuard\*` SPI implementations (`L4-32`, `L2-29`):
 *    - `DatabaseDynamicRoleSource` (`implements AzGuard\Contracts\Sources\DynamicRoleSource`, which composes
 *      `AzGuard\Contracts\Sources\ProvidesGrants` AND `AzGuard\Contracts\Sources\FiltersQueries`; registered
 *      via `SourceDescription`; `grants(SubjectRef, array $scopes, EvaluationContext): iterable`, metadata in `Grant::fields()`).
 *    - `ActiveRoleGrantCondition` (`implements GrantCondition, FiltersAccessQueries`, enforcing strict DSD
 *      `|active_roles| = 1` via `$grant->fields()['role_id'] === $ctx->activeRoleId`).
 *    - `PreResolvedOrgScopeCompiler` (`implements FiltersAccessQueries`; the `FiltersQueries::contextsCovering()`
 *      prohibition applies strictly to conditions and restrictions, NOT to `DynamicRoleSource`).
 *    - `TariffEntitlementRestriction` (`implements Restriction, FiltersAccessQueries`,
 *      `exemptsSuperAdmin(): false`, `RestrictionResult::pass()` / `deny('tariff_feature_disabled')` — snake_case ONLY).
 *    - Batch decisions invoke real `AzGuard\Contracts\Panels\PanelAccess::decideMany($requests)` (`L2-29`).
 * 5. Authenticated Tx0 Read & Joint Authority Write Root (`L2-04`, `L2-05`):
 *    - Ordinary request Tx0 reads execute inside a dedicated short `BEGIN READ ONLY` transaction initialized
 *      via `TenantSqlTransaction::readOnly()` / narrow `SECURITY DEFINER` `access.begin_authz_read_ctx(...)`
 *      setting the 6 verified GUCs while keeping the outer write handler at `DB::transactionLevel() === 0`
 *      (keeping `authority_transaction` armed); Tx1 validates `access.acc_epoch_fence` via 1 `FOR SHARE` query
 *      (or narrow `SECURITY DEFINER` `access.verify_epoch_fence_v1()` from sibling cells per `L2-10`).
 *    - Commands mutating `azg_*` / `acc_*` authority tables enter `AzGuard`'s joint host/authority transaction
 *      root from `DB::transactionLevel() === 0`, initialize the 6-GUC RLS context inside that root before
 *      first protected access, and commit host mutation + `acc_epoch_fence` bump + outbox insert atomically.
 */
return [
    'panels' => [
        'providers' => [
            \AccessControl\Infrastructure\AzGuard\Panels\FlexCrmAccessPanelProvider::class,
        ],
    ],

    'defaults' => [
        'models' => [
            'role_grant' => RoleGrant::class,
            'permission_grant' => PermissionGrant::class,
            'permission' => Permission::class,
        ],

        'resource_prefix' => true,

        'cache' => [
            // Tenant-isolated Redis 7 store (`config('tenant.cache_stores')`); never uses `session.store`.
            'store' => env('AZGUARD_CACHE_STORE', 'tenant'),
            'ttl' => (int) env('AZGUARD_CACHE_TTL', 300),
            'generation' => (int) env('AZGUARD_CACHE_GENERATION', 1),
        ],

        'consistency' => [
            'reads' => 'primary',         // primary | default
            'state_refresh' => 'request', // request | check
        ],

        'trace_decisions' => (bool) env('AZGUARD_TRACE_DECISIONS', false),

        // FQCN resolvers only (never closures — survives `php artisan config:cache`).
        'tenants' => [
            'resolvers' => [
                \AccessControl\Infrastructure\AzGuard\FlexCrmTenantResolver::class,
            ],
        ],

        'scopes' => [
            'resolvers' => [
                \AccessControl\Infrastructure\AzGuard\CompanyScopeResolver::class,
            ],
        ],
    ],

    'gate' => [
        'enabled' => true,
    ],

    'decision_sets' => [
        'max_subjects' => (int) env('AZGUARD_MAX_SET_SUBJECTS', 500),
    ],

    // Disabled here: expired grant pruning executes via unified `tasks.sys_wakeups` / `WakeupDriver` (0 per-module crons).
    'schedule' => [
        'enabled' => false,
        'prune_expired' => null,
    ],

    'cache' => [
        'max_memo_entries' => 1024,
        'max_state_entries' => 1024,
        'namespace' => env('AZGUARD_CACHE_NAMESPACE', 'flexcrm-azg-v1'),
        // >= 32-byte HMAC signing secret loaded from dir-mounted `/run/secrets/<cell>/azguard_cache_key`.
        'signing_key' => env('AZGUARD_CACHE_SIGNING_KEY'),
        'key_id' => env('AZGUARD_CACHE_KEY_ID', 'k1'),
        'previous_keys' => [],
        // Upstream `PR-A1` (`P0.3`, `L1-13`): key registered in `config.schema.json` + `AzGuardOptions.php`;
        // mixes `active_role_id` + epoch vector into `PermissionSetCache::key()` (`PermissionSetCache.php:77-92`).
        'salt_provider' => \AccessControl\Infrastructure\AzGuard\ActiveRoleCacheKeySaltProvider::class,
    ],

    'catalog' => [
        'build_id' => env('AZGUARD_BUILD_ID'),
        'cache_path' => null,
    ],

    'storages' => [
        'default' => [
            // Null static connection; upstream `PR-A2` (`P0.3`, `L1-13`, `L2-04`, `L2-05`) registers BOTH
            // `connection_resolver` and `transaction_initializer` (`TransactionContextInitializer`) in
            // `config.schema.json` + `AzGuardOptions.php` to resolve active `acc_<hex>` dynamically at Tx0
            // and initialize the 6-GUC RLS context inside AzGuard's joint authority transaction root.
            'connection' => null,
            'connection_resolver' => \AccessControl\Infrastructure\AzGuard\TenantDynamicConnectionResolver::class,
            'transaction_initializer' => \AccessControl\Infrastructure\AzGuard\FlexCrmTransactionContextInitializer::class,
            'table_prefix' => 'azg_',
            'host_keys' => 'uuid',
        ],
    ],

    // Strictly UUIDv7 across all subjects, roles, companies, and resources (`H1`, PG 19 `uuidv7()`).
    'ids' => [
        'host_keys' => 'uuid',
    ],

    // Named grant sources passed to panels via `permissions(['dynamic_roles'])` (`L4-32`):
    // `DatabaseDynamicRoleSource` implements `P0.3` `DynamicRoleSource` (`ProvidesGrants` + `FiltersQueries`).
    'sources' => [
        'dynamic_roles' => [
            'provider' => \AccessControl\Infrastructure\AzGuard\DatabaseDynamicRoleSource::class,
            'contract' => \AzGuard\Contracts\Sources\DynamicRoleSource::class,
            'schema' => 'access',
            'roles_table' => 'access.acc_roles',
            'permissions_table' => 'access.acc_role_permissions',
            'assignments_table' => 'access.acc_user_role_assignments',
            'active_role_sessions_table' => 'access.acc_active_role_sessions',
            'epoch_fence_table' => 'access.acc_epoch_fence',
            'grant_condition' => \AccessControl\Infrastructure\AzGuard\ActiveRoleGrantCondition::class,
            'tariff_restriction' => \AccessControl\Infrastructure\AzGuard\TariffEntitlementRestriction::class,
        ],
    ],

    'discovery' => [
        'permissions' => 'Permissions',
        'policies' => 'Policies',
        'roles' => 'Roles',
        'scopes' => 'Scopes',
        'abilities' => 'Abilities',
        'queries' => 'Queries',
        'shared' => 'Shared',
    ],
];
