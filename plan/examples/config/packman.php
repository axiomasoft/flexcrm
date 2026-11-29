<?php

declare(strict_types=1);

/**
 * Canonical `axiomasoft/packman` (`0.1.2` + `P0.6` upgrade) root configuration for all 5 FlexCRM macro-cells
 * (`apps/<cell>/config/packman.php`).
 *
 * Verified against real `packman/{core,schema,modules,panels,devtools}` (`ADR-002`, `ADR-007`, `ADR-009`, `P0.6`,
 * `S21`, `L1-07`, `L1-14`, `L1-15`, `L1-33`, `L1-38`):
 * 1. `packman.schema.auto_load_migrations = false` (`S21`):
 *    - Enforced BOTH here AND in `RuntimeServiceProvider::register()` + `$app->booting(...)` (upstream package
 *      default in `packman-schema.php` remains `true` for BC per `D-06`).
 *    - CI gate `VendorMigrationLeakTest` boots every cell and asserts `0` paths matching `vendor/axiomasoft/*`,
 *      `vendor/knowkit/*`, `vendor/agentools/*`, or `.private/*` in `app('migrator')->paths()` (`L1-33`).
 *    - Companion file `config/packman-schema.php` mirrors `'auto_load_migrations' => false`, `'table_prefix' => 'pmn_'`.
 * 2. RFC 9457 Problem URN Prefix: `'errors.urn_prefix' => 'urn:flexcrm:error'`.
 * 3. `modules` (`L1-07`):
 *    - Deterministic compiled manifest at `bootstrap/cache/modules.php` (zero runtime discovery under `dont-discover: ["*"]`).
 *    - Tables `org.mod_modules`, `org.mod_records`, `org.mod_lifecycle_log` (`ENABLE + FORCE RLS`).
 *    - Vertical modules use **composition** (`implements VerticalModuleContract` + separate `ExtensionPlugin`, NEVER
 *      `extends ExtensionPlugin` to avoid PHP fatal `manifest()` collision) and **`ddl_mode => 'schema_set_managed'`**
 *      on `DatabaseModuleLifecycle` (upstream BC default `'runtime_ddl'`): all vertical DDL runs strictly via
 *      `SchemaSet` / `cp_fleet_migrations` with ZERO runtime `CREATE/ALTER/DROP TABLE` across enable, upgrade,
 *      and uninstall (including uninstall with data removal).
 * 4. `panels` (`SavedViews`, `L1-14`, `L1-15`):
 *    - `tasks.sys_saved_views` & `tasks.sys_saved_view_scopes` (`ENABLE + FORCE RLS`) enforce
 *      `workspace_id = company_id::text` (L2 company isolation), preserving the composite 1,024-char string
 *      `scope_key` (optional additive typed `workspace_uuid` column — never breaking composite `scope_key`).
 *    - Upstream `P0.6` moves `$this->authorize()` OUTSIDE `$this->db()->transaction()` in BOTH
 *      `SqlSavedViewRepository::delete()` AND `SqlSavedViewRepository::setDefault()` (preventing AzGuard
 *      `authority_transaction` crash), then revalidates scope & authorization fence under lock.
 * 5. `devtools` — All **18** Real Packman Quality Gates (`GateRunner::default()`, `L1-38`):
 *    - 16 core gates + 17th `MigrationLoadingGate` + 18th `ZeroLeakageGate`, executed alongside FlexCRM's
 *      12-step `tools/bin/gate` (`W1..W12`, Deptrac 3.0 0-baseline, ShipMonk 1.8.4, PHPStan 2.3 + 9
 *      `packman-modules` rules + 9 AST-Facts Collectors).
 */
return [
    // Native `packman/packages/core/config/packman.php` keys:
    'unsafe' => [
        'allow_in_production' => (bool) env('PACKMAN_ALLOW_UNSAFE', false),
    ],

    'errors' => [
        'urn_prefix' => 'urn:flexcrm:error',
    ],

    'acknowledged_dangerous_modes' => [],

    // S21: `config('packman.schema.auto_load_migrations') === false` checked by azguard, chatom, commerz, vaulter, tariffler, vaulter-ai.
    'schema' => [
        'auto_load_migrations' => false,
        'connection' => env('PACKMAN_SCHEMA_CONNECTION'),
        'table_prefix' => 'pmn_',
        'module_prerequisite_set' => 'axiomasoft/packman-modules:tenant',
    ],

    // Mirrors `config/modules.php` (`axiomasoft/packman-modules` `0.1.2` + `P0.6`).
    'modules' => [
        'connection' => env('PACKMAN_MODULES_CONNECTION', 'tenant'),
        'cache' => [
            'store' => env('PACKMAN_MODULES_CACHE_STORE', 'tenant'),
            'ttl' => (int) env('PACKMAN_MODULES_CACHE_TTL', 3600),
            'prefix' => env('PACKMAN_MODULES_CACHE_PREFIX', 'flexcrm_modules'),
        ],
        'cache_path' => 'bootstrap/cache/modules.php',
        'lock_key' => 'modules:lifecycle-graph',
        'compiler_package' => 'axiomasoft/packman-modules',
        // Upstream `P0.6` (`L1-07`): selects zero-runtime-DDL `SchemaSet`-managed lifecycle on `DatabaseModuleLifecycle`
        // (upstream BC default is `'runtime_ddl'`). Zero runtime CREATE/ALTER/DROP TABLE on enable/upgrade/uninstall.
        'ddl_mode' => 'schema_set_managed',
        'tables' => [
            'modules' => 'org.mod_modules',
            'records' => 'org.mod_records',
            'lifecycle_log' => 'org.mod_lifecycle_log',
        ],
        'registry_schema' => 'packman-registry/1',
        'compile_command' => 'modules:compile',
    ],

    // Mirrors `config/packman-panels.php` (`axiomasoft/packman-panels` `0.1.2` + `P0.6` `SavedViews`).
    'panels' => [
        'provider_tag' => 'packman.panels.providers',
        'views' => [
            'connection' => env('PACKMAN_PANELS_VIEWS_CONNECTION', 'tenant'),
            'table' => 'tasks.sys_saved_views',
            'scopes_table' => 'tasks.sys_saved_view_scopes',
            // L2 holding isolation binding: preserves composite 1,024-char `scope_key` string (`L1-15`),
            // with optional additive typed `workspace_uuid` column mapped to active `company_id`.
            'workspace_id_strategy' => 'company_id_text',
            'preserve_composite_scope_key' => true,
            'additive_workspace_uuid_column' => true,
            // Upstream `P0.6` (`L1-14`): BOTH `delete()` AND `setDefault()` authorize strictly outside DB TX (`Tx0`).
            'authorize_mutations_outside_transaction' => true,
        ],
        'defaults' => [
            'resource_prefix' => true,
            'cache' => [
                'store' => 'tenant',
                'ttl' => 300,
                'generation' => 1,
            ],
            'consistency' => [
                'reads' => 'primary',
                'state_refresh' => 'request',
            ],
            'trace_decisions' => false,
        ],
    ],

    // Canonical 18-Gate Packman DevTools Profile (`GateRunner::default()`, `P0.6`, `L1-38`).
    'devtools' => [
        'profile' => 'flexcrm-strict-l13-php86',
        'fail_closed' => true,
        'expected_gate_count' => 18,
        'gates' => [
            // Architecture (4)
            'package-graph' => ['enabled' => true, 'acyclic_dag' => true, 'forbid_corex_monolith' => true],
            'module-layout' => ['enabled' => true, 'layers' => ['Contracts', 'Domain', 'Application', 'Infrastructure', 'Presentation']],
            'ownership' => ['enabled' => true, 'strict_manifest_owners' => true],
            'attributes-architecture' => ['enabled' => true, 'enforce_api_internal' => true],

            // Boundaries (5)
            'config-composition' => ['enabled' => true, 'forbid_closures_in_config' => true, 'closed_options_schemas' => true],
            'runtime-globals' => ['enabled' => true, 'forbid_env_outside_config' => true, 'forbid_session_advisory_locks' => true],
            'provider-size' => ['enabled' => true, 'max_loc' => 80],
            'table-ownership' => ['enabled' => true, 'zero_cross_schema_fks' => true, 'require_schema_prefix' => true],
            'table-write-ownership' => ['enabled' => true, 'forbid_direct_system_table_writes' => true],

            // Contracts (5 — incl. 17th Gate `MigrationLoadingGate`, `L1-38`)
            'php-api' => ['enabled' => true, 'php_floor' => '8.6', 'shared_packages_floor' => '>=8.4 <8.7'],
            'error-registry' => ['enabled' => true, 'urn_prefix' => 'urn:flexcrm:error', 'rfc9457' => true],
            'extension-contract' => ['enabled' => true, 'composition_over_inheritance' => true],
            'schema-gate' => ['enabled' => true, 'auto_load_migrations' => false, 'zero_vendor_migrator_paths' => true],
            'migration-loading' => [
                'enabled' => true,
                'gate_class' => \Packman\DevTools\Gates\MigrationLoadingGate::class,
                'require_auto_load_guard_key' => 'packman.schema.auto_load_migrations',
                'scanned_vendor_prefixes' => ['vendor/axiomasoft/*', 'vendor/knowkit/*', 'vendor/agentools/*', '.private/*'],
            ],

            // Quality (4 — incl. 18th Gate `ZeroLeakageGate`, `L1-38`)
            'package-docs' => ['enabled' => true, 'zero_product_literals_in_packages' => true],
            'naming' => ['enabled' => true, 'mcp_two_segment_canonical' => true],
            'quality-ceiling' => ['enabled' => true, 'phpstan_level' => 'max', 'deptrac_skip_violations' => 0],
            'zero-leakage' => [
                'enabled' => true,
                'gate_class' => \Packman\DevTools\Gates\ZeroLeakageGate::class,
                'forbidden_literals' => ['flexcrm', 'edufy', 'school_id', 'construction', 'smeta', '402-fz'],
                'case_insensitive' => true,
            ],
        ],
    ],
];
