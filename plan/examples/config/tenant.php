<?php

declare(strict_types=1);

/**
 * Canonical `axiomasoft/tenant-laravel` (`1.0.0`) configuration for Plane 2 FlexCRM macro-cells
 * (`apps/crm-core`, `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`).
 *
 * Verified against `Tenant\Laravel\Configuration\TenantOptions::fromArray()` closed allowlist:
 *   ['runtime_profile', 'central_connection', 'cache_stores', 'central_cache_stores',
 *    'facilities', 'storage_driver', 'shared'] + upstream PR-T1 top-level 'database_search_path'.
 *
 * Hard Architectural Invariants:
 * 1. `runtime_profile` = 'laravel-pg-database' with `facilities.database` strictly `bool` (`true`);
 *    multi-schema `search_path` is passed via top-level `database_search_path` (upstream PR-T1,
 *    `TenantFacilitiesRegistrar.php:108`) with `pg_temp` pinned strictly last (`ADR-012`, `T07`).
 *    `public` is NEVER listed in `database_search_path` (`public.tenant_binding` is always qualified).
 * 2. Three strictly separated Redis 7 stores (`--appendonly yes --appendfsync everysec --maxmemory-policy noeviction`):
 *    - `cache.default`  => 'tenant'          (MUST be listed in `tenant.cache_stores`)
 *    - `cache.stores.central` => 'central'   (MUST be sole entry in `tenant.central_cache_stores`, count === 1)
 *    - `session.store`  => 'flexcrm_session' (isolated Redis DB/prefix; NEVER overlaps `tenant` or `central`;
 *      `cache:clear` NEVER invalidates sessions — verified by `T02` & `TenantQueueRegistrar.php:119`).
 * 3. `facilities.session` = `false` with explicit `shared.session` owner/purpose because Global Identity SSO
 *    sessions (`H1..H4`, `ADR-016`) are owned centrally by `apps/control-plane` (`flexcrm_control.identity`).
 * 4. `facilities.storage` = `false` with explicit `shared.storage` owner/purpose because binary file custody
 *    is owned exclusively by `apps/office-files` (`Vaulter` Zero-AGPL S3 CAS, Invariant `#33`).
 * 5. Level-2 Holding Scope (`ExtensionRef` `'flexcrm:org_scope'`, version `1`, `required: true`, refs:
 *    `[companyId, companyMode, activeRoleId, orgEpoch, actorId]`, keys <= 48B / values <= 128B) is wired
 *    programmatically in `RuntimeServiceProvider` via `OrgScopeFacility` (`Tenant\Contracts\Runtime\Facility`,
 *    stage `'product'`) and `OrgScopeExtensionDecoder` (`Tenant\Contracts\Context\ExtensionDecoder`) — NOT as
 *    an unknown config key so `TenantOptions::rejectUnknownKeys()` passes fail-closed.
 * 6. Queue invariants enforced at boot (`TenantQueueRegistrar.php:99-119`):
 *    - `queue.connections.database.after_commit === false`
 *    - `queue.connections.sync.after_commit === false`
 *    - `queue.failed.database === 'central'`
 * 7. Per-cell `TENANT_DB_SEARCH_PATH` examples (pg_temp strictly last, `ext` for PG 19 extensions):
 *    - `apps/crm-core`:     org,access,crm,tasks,office_ops,commerce,vert_construction,integration,ext,pg_temp
 *    - `apps/office-files`: files,integration,ext,pg_temp
 *    - `apps/comms-social`: comms,social,audit,integration,ext,pg_temp
 *    - `apps/ai-gateway`:   ai,ai_agt,ai_knk,ai_pxm,integration,ext,pg_temp
 */
return [
    'runtime_profile' => 'laravel-pg-database',

    // Non-'tenant' central connection referencing `flexcrm_control` (`provisioning.tenant_pg_*` catalog).
    'central_connection' => env('TENANT_CENTRAL_CONNECTION', 'central'),

    // Upstream PR-T1 (`P0.2`): validated by `SchemaSearchPath` (forbids `pg_*`/`information_schema`/`public`,
    // pins `pg_temp` last, and re-applied per TX via `TenantSqlTransaction` for PgBouncer compatibility).
    'database_search_path' => array_values(array_filter(
        array_map(
            'trim',
            explode(
                ',',
                (string) env(
                    'TENANT_DB_SEARCH_PATH',
                    'org,access,crm,tasks,office_ops,commerce,vert_construction,integration,ext,pg_temp',
                ),
            ),
        ),
        static fn (string $schema): bool => $schema !== '',
    )),

    // Store #1: tenant-prefixed Redis 7 cache (`config('cache.default') === 'tenant'`).
    'cache_stores' => ['tenant'],

    // Store #2: central Redis 7 store (`count === 1` asserted by `TenantQueueRegistrar::register()`).
    // Store #3 (`flexcrm_session`) is configured solely in `config/session.php` (`session.store`).
    'central_cache_stores' => ['central'],

    // All 4 keys MUST remain strict booleans (`TenantFacilitiesOptions::fromArray()`).
    'facilities' => [
        'database' => true,
        'cache' => true,
        'session' => false,
        'storage' => false,
    ],

    // Non-empty string required by `TenantOptions`; actual binary writes go through `Vaulter` S3 CAS.
    'storage_driver' => env('TENANT_STORAGE_DRIVER', 's3'),

    // Every disabled facility MUST declare non-empty `owner` and `purpose` strings.
    'shared' => [
        'session' => [
            'owner' => 'flexcrm:control-plane-idp',
            'purpose' => 'cross-account-global-idp-session-h1-h4-on-dedicated-redis-session-store',
        ],
        'storage' => [
            'owner' => 'flexcrm:office-files-vaulter',
            'purpose' => 'zero-agpl-s3-cas-custody-with-402fz-legal-hold-and-clamav',
        ],
    ],
];
