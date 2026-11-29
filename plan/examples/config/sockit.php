<?php

declare(strict_types=1);

/**
 * Canonical `axiomasoft/sockit` (`0.1.0` + `P0.6` upgrade) configuration for `apps/comms-social/config/sockit.php`.
 *
 * Verified against `SocKit\Schema\Internal\StorageDeployment`, `ReadinessCatalog.php:36`,
 * `ADR-048`, `ADR-049`, `P0.6` (`CompanyFeedStorePort` binary Go/No-Go gate G1..G6), `L1-06`, `L1-17`, and `L2-32`:
 *
 * 1. Headless Panel in PG 19 Schema `social` (`--connection=comms_social --schema=social --prefix=sck_`):
 *    - Target schema `social` is declared on `FlexCrmSocialPanelProvider` (`PanelStorage::$schema`,
 *      already implemented in upstream `sockit`) and the DB connection `search_path` — NEVER as a
 *      `schema` key inside `storage.deployments.<conn>` (which allows ONLY `['cluster', 'endpoint', 'aliases']`,
 *      where `endpoint` and each alias MUST be `['host' => string, 'port' => int]`).
 *    - **Post-`P0.6` Opt-In RLS Posture (`L1-06`, `L2-32`):**
 *      Upstream `P0.6` adds `rls_mode => 'disabled' | 'enforced'`, keeping **`'disabled'` as the upstream
 *      backward-compatible default** for existing consumers. FlexCRM's upgraded host panel explicitly sets
 *      **`rls_mode => 'enforced'`** below, installing PG 19 `ENABLE + FORCE ROW LEVEL SECURITY` tenant policies
 *      on all 10 `social.sck_*` tables (alongside `ENABLE + FORCE RLS` on host `social.feed_*` and
 *      `social.activity_stream_entries`) and qualifying via `sockit:doctor --schema=social` and cross-company
 *      negative reads under `comms_social_runtime` (`NOBYPASSRLS`).
 *    - `packman.schema.auto_load_migrations = false` (`S21`) MUST be set in `config/packman.php`.
 * 2. Dotted Kebab-Case `SurfaceKindId` Declarations (registered by `FlexCrmSocialSurfaceProvider`):
 *    - `flexcrm.company-feed`, `flexcrm.department-feed`, `flexcrm.group-feed`,
 *      `flexcrm.announcements`, `flexcrm.holding-feed`.
 * 3. `ActionAuthorizer` + `TariffGatedActionAuthorizer` Decorator (Zero Circular DI):
 *    - Concrete `FlexCrmSocKitActionAuthorizer` (`implements ActionAuthorizer`, handling `'sockit.events.deliver'`
 *      under `ContextProvenance::Worker` and active-role `AzGuard` checks) is bound explicitly in
 *      `CompanyFeedServiceProvider`; `resolvers.authorizer` points to the outer `TariffGatedActionAuthorizer`
 *      decorator enforcing `soc.feed.enabled` & `soc.announcements.requires_ack` (`exemptsSuperAdmin: false`).
 * 4. Upstream `P0.6` Mandatory PRs (`G1`):
 *    - `PR #1`: `Posts::readMany()` reusing `AudienceGate::readMany()` + `Reactions::summaryMany()`.
 *    - `PR #2`: `OutboxResourceGuard` domain-resource owner guard SPI (`OutboxRelay.php:178-183` quarantine fix),
 *      bound to `FlexCrmOutboxResourceGuard` via `CompanyFeedServiceProvider` and `resolvers.outbox_resource_guard`.
 *    - `PR #3` (`L1-17`): `Posts::erase()` performs atomic current-row `content_state` + `erased_at` transition,
 *      nulls `body` (satisfying `InitialSchema.php:50-51,66` `body_retained` CHECK), appends an `'erase'` revision,
 *      AND redacts historical `sck_post_revisions` `body` & `media_refs` while keeping content-free audit metadata
 *      for 152-FZ / GDPR Art. 17 compliance (`ADR-052`).
 *    - `PR #4` (`L1-06`/`L2-32`): Opt-in `rls_mode: 'disabled' | 'enforced'` (default `'disabled'` for upstream BC;
 *      FlexCRM sets `'enforced'`) updating `ReadinessCatalog` to validate active tenant RLS policies when enforced.
 * 5. Binary Go/No-Go Fallback (`ADR-048`): `CompanyFeed` accesses SocKit strictly behind `CompanyFeedStorePort`;
 *    if any G1..G6 gate fails at `T-5d`, `CompanyFeedServiceProvider` swaps to `ChatomFeed` with zero API/table changes.
 */
return [
    'storage' => [
        // Post-P0.6 FlexCRM host sets `'enforced'` (`ENABLE + FORCE RLS` on `social.sck_*`);
        // upstream package default remains `'disabled'` strictly for upstream backward compatibility (`L1-06`, `L2-32`).
        'rls_mode' => env('SOCKIT_RLS_MODE', 'enforced'),

        // Strictly `['cluster', 'endpoint' => ['host', 'port'], 'aliases']` per connection (`StorageDeployment::assertConsistent()`).
        'deployments' => [
            'comms_social' => [
                'cluster' => env('SOCKIT_PG_CLUSTER', 'flexcrm-pg19-cell01'),
                'endpoint' => [
                    'host' => env('DB_HOST', 'postgres'),
                    'port' => (int) env('DB_PORT', 5432),
                ],
                'aliases' => [],
            ],
            'tenant' => [
                'cluster' => env('SOCKIT_PG_CLUSTER', 'flexcrm-pg19-cell01'),
                'endpoint' => [
                    'host' => env('DB_HOST', 'postgres'),
                    'port' => (int) env('DB_PORT', 5432),
                ],
                'aliases' => [],
            ],
        ],
    ],

    'events' => [
        'source_generation' => (string) env('SOCKIT_EVENTS_SOURCE_GENERATION', '1'),
        'lease_seconds' => 30,
        'retry_seconds' => 5,
        'max_attempts' => 10,
    ],

    'ids' => [
        'strategy' => 'uuid7',
    ],

    // Headless panel declaration (`--connection=comms_social --schema=social --prefix=sck_ --rls-mode=enforced`; zero package HTTP routes).
    'panels' => [
        \CompanyFeed\Infrastructure\SocKit\Panels\FlexCrmSocialPanelProvider::class,
    ],

    // Registers valid dotted kebab-case `SurfaceKindId` surfaces (`flexcrm.company-feed`, `flexcrm.department-feed`,
    // `flexcrm.group-feed`, `flexcrm.announcements`, `flexcrm.holding-feed`).
    'surfaces' => [
        \CompanyFeed\Infrastructure\SocKit\Surfaces\FlexCrmSocialSurfaceProvider::class,
    ],

    'modules' => [
        'enabled' => [
            'sockit.posts',
            'sockit.reactions',
            'sockit.groups',
        ],
        'settings' => [
            'sockit.posts' => [
                'max_body_bytes' => 65536,
                // Upstream P0.6 PR #3 (`L1-17`): 152-FZ erasure nulls current `body`, transitions `content_state`/`erased_at`,
                // appends `'erase'` revision, AND redacts historical `sck_post_revisions` `body` & `media_refs`.
                'erase_nulls_body' => true,
                'erase_redact_historical_revisions' => true,
            ],
        ],
    ],

    // Fail-closed scoped host SPI resolvers (null refuses resolution at runtime).
    'resolvers' => [
        'tenant' => \CompanyFeed\Infrastructure\SocKit\FlexCrmSocKitTenantResolver::class,
        'actor' => \CompanyFeed\Infrastructure\SocKit\FlexCrmSocKitActorResolver::class,
        'contour' => \CompanyFeed\Infrastructure\SocKit\FlexCrmSocKitContourResolver::class,
        'audience' => \CompanyFeed\Infrastructure\SocKit\FlexCrmSocKitAudienceResolver::class,
        // Outer Tariffler decorator wrapping concrete `FlexCrmSocKitActionAuthorizer` (bound separately in DI).
        'authorizer' => \CompanyFeed\Infrastructure\SocKit\TariffGatedActionAuthorizer::class,
        'groups' => \CompanyFeed\Infrastructure\SocKit\FlexCrmSocKitGroupMembership::class,
        'surface_policy' => \CompanyFeed\Infrastructure\SocKit\FlexCrmSocKitSurfaceAudiencePolicy::class,
        'targets' => \CompanyFeed\Infrastructure\SocKit\FlexCrmSocKitTargetResolver::class,
        // Upstream P0.6 PR #2 (`OutboxRelay.php:178-183`): prevents 100% quarantine of posts/groups/reactions outbox events.
        'outbox_resource_guard' => \CompanyFeed\Infrastructure\SocKit\FlexCrmOutboxResourceGuard::class,
    ],

    // Fail-closed baseline PrivacyFloor (internal enterprise tenant contours; public external feed forbidden).
    'privacy' => [
        'floor' => [
            'allowed_scopes' => ['direct', 'group', 'contour'],
            'default_scope' => 'contour',
            'max_scope' => 'contour',
            'minor_default_scope' => 'direct',
            'minor_max_scope' => 'group',
            'contour_levels' => ['department', 'company', 'holding'],
        ],
    ],
];
