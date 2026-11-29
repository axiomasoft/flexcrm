<?php

declare(strict_types=1);

use Vaulter\Events\Outbox\Models\OutboxEvent;
use Vaulter\Schema\AutoIncrementIds;
use Vaulter\Schema\UlidIds;
use Vaulter\Schema\Uuid7Ids;

/**
 * Canonical `axiomasoft/vaulter` (`1.0.0`) core configuration for `apps/office-files/config/vaulter.php`.
 *
 * STRICTLY CLOSED ALLOWLIST (`Vaulter\Configuration\VaulterOptions::fromArray()`):
 *   EXACTLY 11 top-level keys: ['database', 'ids', 'tenancy', 'security', 'modules',
 *   'routes', 'outbox', 'idempotency', 'schedule', 'observability', 'models'].
 *   Any extra top-level key throws `Packman\Config\Exceptions\InvalidConfiguration` at boot!
 *   Closures are also forbidden anywhere in this array (`VaulterOptions::assertNoClosures()`).
 *
 * Placement & Security Invariants (`ADR-027`..`ADR-034`, `P0.4`, `L1-08`, `L1-09`, `L1-16`, `L2-23`, `L3-43`):
 * 1. All 74 active `v_*` tables (31 base [webhooks=false] + 6 collab + 11 sheets + 6 editor-pro + 20 vaulter-ai)
 *    + host tables (`v_node_ancestors`, `ref_org_members`, `crm_entity_acl_entries`, `doc_templates`,
 *    `doc_render_jobs`, `doc_legal_holds`) live in tenant DB `acc_<hex>` schema `files` (`ENABLE + FORCE RLS`
 *    with dual GUC `flexcrm.company_id` + `vaulter.tenant_id`).
 * 2. `packman.schema.auto_load_migrations = false` (`S21`) MUST be set in `config/packman.php`.
 * 3. `ids.strategy = 'uuid7'` and `ids.host_keys = 'uuid'` (36-char lowercase UUIDv7 everywhere;
 *    requires `P0.4` 8-file UUID fixes in `vaulter-collaboration`, `vaulter-sheets`, `vaulter-editor-pro`).
 * 4. Binary Custody: Zero-AGPL S3 (`SeaweedFS` Apache-2.0 / `Ceph RGW` LGPL / RU S3; MinIO & Garage BANNED)
 *    with startup `If-None-Match: "*"` conditional PUT self-test (`412`), `ClamAV >= 1.5.5` (`zINSTREAM\0`),
 *    strictly `GC_retention_hours > PITR_window_hours + 48h` (`217h` for 168h PITR, `L1-16`/`L3-43`),
 *    and `ext-sodium` 4 MiB seekable `XChaCha20-Poly1305` (`VAULTER-SECRETSTREAM-1\0`, `SegmentedSecretStreamCipher`).
 * 5. Host SPI bindings registered in `DocumentVaultServiceProvider` (<= 80 LOC):
 *    - `Vaulter\Contracts\Tenancy\TenantResolver` -> `FlexCrmVaulterTenantResolver`
 *    - `Vaulter\Media\Encryption\KeyManagementPort` -> `FlexCrmKeyManagementPort` (4 MiB seekable ext-sodium KEK/DEK)
 *    - `Vaulter\Media\Contracts\Cas\ContentScanner` -> `Vaulter\Media\Content\ClamAvContentScanner` (`>= 1.5.5`, fail-closed, `L1-16`)
 *    - `Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard` -> `DocumentVault\Infrastructure\Vaulter\FlexCrmNodeDeletionGuard`
 *      (402-FZ `HTTP 423`, pinned FQCN `L1-09` matching `P5.2`; `PurgeDriveStepAction` carries trusted tenant ref and establishes
 *      transaction-local GUCs via one parameterized `SELECT set_config(...)` BEFORE reading `$drive` using real
 *      `$drive->tenant_id` — distinguishing unverifiable lookup from completed purge per `L1-08`/`L2-23`)
 *    - `Vaulter\Drive\Contracts\Access\PermissionDriver` -> `Vaulter\AzGuard\EnumeratingAzGuardPermissionDriver`
 *      (`L1-09`: public upstream enumerating driver implementing `PermissionDriver` + `EnumeratesRoleSubjects`
 *      instead of non-enumerating `final AzGuardPermissionDriver`, receiving host `FlexCrmSubjectEnumerator`
 *      for active-role-only enumeration; rejects `PR-V1` explicit DENY and uses `AccessResolver::evaluateMany()` per `L2-29`).
 */
return [
    'database' => [
        // Must match `vaulter-ai.database.connection` (`AiDocumentsSchema::assertSameConnectionAsCore()`).
        'connection' => env('VAULTER_DB_CONNECTION', 'tenant'),
        'table_prefix' => env('VAULTER_TABLE_PREFIX', 'v_'),
        // Defense-in-depth: forbid direct Eloquent mutations bypassing Vaulter operations.
        'write_guard' => (bool) env('VAULTER_DB_WRITE_GUARD', true),
    ],

    'ids' => [
        'strategy' => 'uuid7',
        'host_keys' => 'uuid',
        'strategies' => [
            'bigint' => AutoIncrementIds::class,
            'ulid' => UlidIds::class,
            'uuid7' => Uuid7Ids::class,
        ],
    ],

    'tenancy' => [
        'enabled' => true,
        'resolver' => \DocumentVault\Infrastructure\Vaulter\FlexCrmVaulterTenantResolver::class,
        // Sets transaction-local `vaulter.tenant_id` alongside unified `flexcrm.*` GUCs in `TenantSqlTransaction`.
        'rls' => (bool) env('VAULTER_TENANCY_RLS', true),
    ],

    'security' => [
        'accepted_risks' => [],
    ],

    // Active profile yields 74 `v_*` tables (`webhooks => false` omits 2 webhook tables).
    // Per-tenant tariff gating runs dynamically via `Tariffler` + `PerTenantPluginActivationResolver` (`P0.4`).
    'modules' => [
        'core' => true,
        'media' => true,
        'drive' => true,
        'documents' => (bool) env('VAULTER_MOD_DOCUMENTS', true),
        'collaboration' => (bool) env('VAULTER_MOD_COLLABORATION', true),
        'review' => (bool) env('VAULTER_MOD_REVIEW', true),
        'exchange' => (bool) env('VAULTER_MOD_EXCHANGE', true),
        'sheets' => (bool) env('VAULTER_MOD_SHEETS', true),
        'sheets-realtime' => (bool) env('VAULTER_MOD_SHEETS_REALTIME', true),
        'webhooks' => false,
    ],

    'routes' => [
        'prefix' => env('VAULTER_ROUTE_PREFIX', 'api/v1/vaulter'),
        'middleware' => [
            'authenticated' => ['api', 'flexcrm.tenant.context'],
            'public' => ['api'],
            'hub' => ['api'],
        ],
        'rate_limits' => [
            'public' => (int) env('VAULTER_RATE_LIMIT_PUBLIC_PER_MINUTE', 60),
            'uploads' => (int) env('VAULTER_RATE_LIMIT_UPLOADS_PER_MINUTE', 120),
        ],
    ],

    'outbox' => [
        'settle_window_seconds' => 300,
        'retention_seconds' => 604800,
        'max_consumer_hold_seconds' => 604800,
        'dead_retention_seconds' => 2592000,
        'lease_seconds' => 60,
        'batch' => 100,
        'max_attempts' => 10,
        'backoff_base_seconds' => 2,
        'backoff_cap_seconds' => 3600,
    ],

    'idempotency' => [
        'ttl_seconds' => 86400,
    ],

    // Disabled in favor of unified `WakeupDriver` / maintenance workers (0 per-module crons).
    'schedule' => [
        'enabled' => (bool) env('VAULTER_SCHEDULE_ENABLED', false),
        'outbox_relay' => 'everyMinute',
        'outbox_prune' => 'hourly',
        'idempotency_prune' => 'dailyAt:03:30',
    ],

    'observability' => [
        'enabled' => (bool) env('VAULTER_OBSERVABILITY_ENABLED', true),
        'recorder' => env('VAULTER_OBSERVABILITY_RECORDER'),
        'tracing' => [
            'enabled' => (bool) env('VAULTER_TRACING_ENABLED', true),
            'recorder' => env('VAULTER_TRACING_RECORDER'),
        ],
    ],

    'models' => [
        'outbox' => OutboxEvent::class,
    ],
];

/*
|--------------------------------------------------------------------------
| Companion Satellite Config Files (MUST live in separate `config/*.php` files
| to obey `VaulterOptions::fromArray()` closed 11-key allowlist!)
|--------------------------------------------------------------------------
|
| 1) `apps/office-files/config/vaulter-media.php` (Zero-AGPL S3 CAS + ext-sodium 4 MiB + PITR-safe GC):
|    [
|        'disk'           => env('VAULTER_DISK', 'vaulter_s3'), // SeaweedFS (Apache-2.0) or Ceph RGW (LGPL); conditional PUT `If-None-Match: "*"`
|        'dedup'          => ['scope' => 'tenant'],             // Strictly per-tenant; never cross-account dedup
|        // Strictly `> PITR_window_hours(168) + 48 = 216h` (`L1-16`, `L3-43`): minimum whole-hour value is `217`!
|        'gc'             => [
|            'grace_hours'        => (int) env('VAULTER_GC_GRACE_HOURS', 217),
|            'orphan_grace_hours' => (int) env('VAULTER_GC_ORPHAN_GRACE_HOURS', 217),
|        ],
|        'scrub'          => ['limit' => 100, 'max_bytes' => 536_870_912, 'max_seconds' => 120],
|        'schedule'       => ['blobs_gc' => null, 'blobs_reconcile' => null],
|        'content_store'  => \Vaulter\Media\Cas\Sha256ContentStore::class,
|        'storage_driver' => \Vaulter\Media\Cas\FlysystemStorageDriver::class, // startup 412 conditional PUT probe
|        'blob_store'     => \Vaulter\Media\Cas\BlobStore::class,
|        'models'         => ['blob' => \Vaulter\Media\Models\Cas\Blob::class],
|        // Host encryption note (`SegmentedSecretStreamCipher`): ext-sodium XChaCha20-Poly1305, 4 MiB segments (4,194,345 B/seg),
|        // 23-byte `VAULTER-SECRETSTREAM-1\0` header; KEK rotation re-wraps `v_blobs.wrapped_dek` in batches of 500.
|    ]
|
| 2) `apps/office-files/config/vaulter-drive.php` (ClamAV >= 1.5.5 + Enumerating AzGuard Driver + Legal Hold Guard):
|    [
|        'scan'           => [
|            'mode'            => 'strict',
|            'required'        => true,
|            // Shipped upstream FQCN (`L1-16`): `Vaulter\Media\Content\ClamAvContentScanner` (NOT `Cas\`)
|            'scanner'         => \Vaulter\Media\Content\ClamAvContentScanner::class, // Unix zINSTREAM\0, ClamAV >= 1.5.5, fail-closed
|            'scanner_key'     => 'clamav',
|            'scanner_version' => '1.5.5',
|            'policy_version'  => 'flexcrm-av-v1',
|        ],
|        'access'         => [
|            // Public enumerating driver (`L1-09`, `Vaulter\Drive\Contracts\Access\PermissionDriver` + `EnumeratesRoleSubjects`)
|            'permission_driver'  => 'azguard_enumerating',
|            'permission_drivers' => [
|                'azguard_enumerating' => \Vaulter\AzGuard\EnumeratingAzGuardPermissionDriver::class,
|            ],
|            'subject_enumerator' => \DocumentVault\Infrastructure\Vaulter\FlexCrmSubjectEnumerator::class,
|        ],
|        'deletion'       => [
|            // Pinned `Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard` FQCN (`L1-09`, matching `P5.2`, 402-FZ `HTTP 423` across all 5 delete paths)
|            'guard' => \DocumentVault\Infrastructure\Vaulter\FlexCrmNodeDeletionGuard::class,
|        ],
|        'features'       => ['grants' => true, 'activity' => true, 'changes' => true, 'share_links' => false, 'public_listing' => false],
|        'downloads'      => ['delivery_mode' => 'strict', 'direct_ttl_seconds' => 60], // Encrypted -> StreamedResponse; Unencrypted -> Nginx `/_internal_files/`
|        'uploads'        => [
|            'max_file_size' => 5_368_709_120, // 5 GiB
|            'resumable'     => ['enabled' => true, 'chunk_size' => 8_388_608, 'max_chunk_size' => 67_108_864, 'session_ttl_hours' => 24],
|        ],
|        'trash'          => ['retention_days' => 30], // Protected by 402-FZ `NodeDeletionGuard` (`HTTP 423`) across all 5 delete paths
|    ]
|
| 3) `apps/office-files/config/vaulter-collaboration.php` (Hocuspocus v4 `:1234/:1235` + Redis Control Push):
|    [
|        'hub'            => [
|            'url'                 => env('VAULTER_COLLAB_URL', 'wss://collab.flexcrm.local:1234'),
|            'jwt_keys'            => env('VAULTER_COLLAB_JWT_KEYS'),        // HS256 >= 32B, distinct from webhook_secret
|            'jwt_active_kid'      => env('VAULTER_COLLAB_JWT_ACTIVE_KID'),
|            'issuer'              => env('VAULTER_COLLAB_ISSUER', 'flexcrm-office-files'),
|            'webhook_secret'      => env('VAULTER_COLLAB_WEBHOOK_SECRET'),
|            'token_ttl'           => 300,
|            'clock_skew'          => 30,
|            'timestamp_tolerance' => 300,
|        ],
|        'control'        => ['transport' => 'redis', 'redis' => ['connection' => 'collab_control']], // `vaulter:collab:control` -> WS 4403
|        'strict_profile' => true, // 4-vector `pv` fencing (`drive:`, `node:`, `subject:`, `global`) -> HTTP 409 on stale write
|        'mode'           => 'durable',
|        'drain'          => ['restore_deadline' => 10, 'cache_store' => 'tenant', 'max_append_tx' => 5],
|    ]
|
| 4) `apps/office-files/config/vaulter-sheets.php` (Univer OSS `1.5.2` Node >= 26.13.1 + `libatomic1`):
|    [
|        'prefix'          => 'api/v1/vaulter-sheets',
|        'runtime_url'     => env('SHEETS_RUNTIME_URL', 'http://vaulter-sheets-runtime:3100'),
|        'realtime'        => ['url' => env('SHEETS_REALTIME_URL', 'wss://sheets.flexcrm.local:3101'), 'owner_token_file' => '/run/secrets/office-files/sheets_realtime_owner.token'],
|        'exchange'        => ['formats' => ['csv', 'xlsx'], 'max_import_bytes' => 33_554_432, 'max_export_bytes' => 33_554_432],
|    ]
|
| 5) `apps/office-files/config/vaulter-ai.php` (20 `v_ai_*` tables in `files`, Redis Streams/Reverb replacing PG LISTEN/NOTIFY):
|    [
|        'database'        => ['connection' => env('VAULTER_DB_CONNECTION', 'tenant'), 'table_prefix' => 'v_'],
|        'route_prefix'    => 'api/v1/vaulter-ai',
|        'middleware'      => ['api', 'flexcrm.tenant.context'],
|        'default_profile' => 'documents',
|        'profiles'        => [
|            'documents' => ['executor' => 'agentools', 'provider_connection' => 'office_model', 'commands' => ['text.replace_exact@1', 'text.insert_block@1', 'text.delete_block@1'], 'approval' => 'human'],
|            'sheets'    => ['executor' => 'agentools', 'provider_connection' => 'office_model', 'commands' => ['sheet.fill_formula@1'], 'approval' => 'human'],
|        ],
|        // Upstream P0.4 (`PR-VAI-2..4`): `auto_load_routes = false`, `v_ai_dispatches.tenant_id` (backfilled before NOT NULL + BEFORE UPDATE trigger),
|        // CSPRNG `v_ai_run_delegations <= 900s`, and `WakeupTransport` (RedisStreams/Broadcast/CursorPoll) suppressing PG `pg_notify()`.
|    ]
*/
