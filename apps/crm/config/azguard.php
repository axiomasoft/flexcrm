<?php

declare(strict_types=1);

use AzGuard\Storage\Models\Permission;
use AzGuard\Storage\Models\PermissionGrant;
use AzGuard\Storage\Models\RoleGrant;

return [
    'panels' => [
        'providers' => [
            \FlexCrm\Modules\Access\Infrastructure\AzGuard\Panels\FlexCrmAccessPanelProvider::class,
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
            'store' => 'tenant',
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
                \FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmTenantResolver::class,
            ],
        ],

        'scopes' => [
            'resolvers' => [
                \FlexCrm\Modules\Access\Infrastructure\AzGuard\CompanyScopeResolver::class,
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
        'salt_provider' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\ActiveRoleCacheKeySaltProvider::class,
        'max_memo_entries' => 1024,
        'max_state_entries' => 1024,
        'namespace' => env('AZGUARD_CACHE_NAMESPACE', 'flexcrm-azg-v1'),
        // >= 32-byte HMAC signing secret loaded from dir-mounted `/run/secrets/<cell>/azguard_cache_key`.
        'signing_key' => env('AZGUARD_CACHE_SIGNING_KEY'),
        'key_id' => env('AZGUARD_CACHE_KEY_ID', 'k1'),
        'previous_keys' => [],
    ],

    'catalog' => [
        'build_id' => env('AZGUARD_BUILD_ID'),
        'cache_path' => null,
    ],

    'storages' => [
        'default' => [
            'connection' => null,
            'connection_resolver' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\TenantDynamicConnectionResolver::class,
            'transaction_initializer' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAzGuardTransactionContextInitializer::class,
            'table_prefix' => 'azg_',
            'host_keys' => 'uuid',
        ],
    ],

    // Strictly UUIDv7 across all subjects, roles, companies, and resources (`H1`, PG 19 `uuidv7()`).
    'ids' => [
        'host_keys' => 'uuid',
    ],

    // Named grant sources passed to panels via `permissions(['dynamic_roles'])` (`L4-32`):
    // `DatabaseDynamicRoleSource` implements `ProvidesGrants` + `ProvidesRoleGrants` + `FiltersQueries`.
    // S21: `packman.schema.auto_load_migrations = false` (enforced globally; mirrored inside source metadata
    // because AzGuardOptions maintains a closed top-level configuration schema).
    'sources' => [
        'dynamic_roles' => [
            'provider' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\DatabaseDynamicRoleSource::class,
            'contract' => \AzGuard\Contracts\Sources\ProvidesGrants::class,
            'auto_load_migrations' => false,
            'schema' => 'access',
            'roles_table' => 'access.acc_roles',
            'permissions_table' => 'access.acc_role_permissions',
            'assignments_table' => 'access.acc_role_assignments',
            'legacy_assignments_table' => 'access.acc_user_role_assignments',
            'active_role_sessions_table' => 'access.acc_active_role_sessions',
            'entity_shares_table' => 'access.acc_entity_shares',
            'account_epochs_table' => 'access.acc_account_epochs',
            'subject_epochs_table' => 'access.acc_subject_epochs',
            'epoch_fence_table' => 'access.acc_epoch_fence',
            'tenant_role_source' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\TenantRoleAndGrantSource::class,
            'scope_evaluator' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\OrgLtreeAssignmentScopeEvaluator::class,
            'resource_scope_resolver' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\EntityResourceScopeResolver::class,
            'grant_condition' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\ActiveRoleGrantCondition::class,
            'stage_grant_condition' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\StageScopeGrantCondition::class,
            'tariff_restriction' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\TariffEntitlementRestriction::class,
            'app_seat_restriction' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\AppSeatEntitlementRestriction::class,
            'over_quota_restriction' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\OverQuotaReadOnlyRestriction::class,
            'four_epoch_salt_provider' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\FourEpochCacheKeySaltProvider::class,
            'guc_transaction_initializer' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmGucTransactionInitializer::class,
            'read_fence_guard' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\EpochFenceReadGuard::class,
            'query_filter' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\AccessScopeQueryFilter::class,
            'before_hook' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\Tx0GuardBeforeHook::class,
            'after_hook' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\ExplainTraceAfterHook::class,
            'change_participant' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\AntiEscalationChangeParticipant::class,
            'subject_model' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmActorSubject::class,
            'subject_resolver' => \FlexCrm\Modules\Access\Infrastructure\AzGuard\ActorSubjectResolver::class,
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
