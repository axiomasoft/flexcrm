<?php

declare(strict_types=1);

/**
 * Canonical `axiomasoft/billium` (`0.1.0`) configuration for `apps/control-plane/config/billium.php`.
 *
 * STRICTLY CLOSED ALLOWLIST (`Billium\Core\Configuration\BilliumOptions::TOP_KEYS` — 17 base keys + `PR-0` `schema`):
 *   ['connection', 'installation_ref', 'runner', 'financial_session', 'idempotency', 'outbox',
 *    'feed', 'inbox', 'runtime_role', 'ledger', 'modules', 'usage', 'rating', 'schedule',
 *    'documents', 'collection', 'execution'] + upstream `P0.7 PR-0` `'schema' => 'billing'`.
 *   EVERY section validates via `ConfigurationValidator::rejectUnknownKeys()` — host-only keys
 *   (`environment`, RU 2026+ 22% VAT tax settings, `FinancialAdmissionToken` dir-mount path, RLS matrix)
 *   MUST live in the companion host config `apps/control-plane/config/flexcrm_billing_host.php` (documented below)!
 *
 * Verified Architectural & Security Invariants (`ADR-061`..`ADR-063`, `ADR-065`, `P0.7`, `L2-30`):
 * 1. `standalone-billium` in `flexcrm_control` schema `billing` (151 `billium_*` tables / 29 migrations baseline,
 *    152 tables / 30 migrations post-`PR-2`: 58 A + 60 B [59+1] + 5 C + 1 D1 [billium_rating_commitment_term] +
 *    3 D2a + 2 D2b + 20 D3 + 3 D4 = 152; 0 in `public`):
 *    - Upstream `P0.7 PR-0` parameterizes target schema `billing` across all 2,090 `public.billium_*` refs,
 *      `LockSet.php:133,137`, `OnlineDdl.php:48,60,99`, AND all 8 hardcoded `'public'` refs in `LedgerPrivileges.php`.
 *    - Upstream `P0.7 PR-1`: usage spec `2027-01` (`usage.fact.v2`, `unit = 'credit'`).
 *    - Upstream `P0.7 PR-2`: `DocumentType::Act` & `DocumentType::UniversalTransfer` (UPD 5.03 + row 5b) + `billium_document_delivery` (+1 table / +1 migration).
 * 2. Two Separate PG 19 Connections (`apps/control-plane/config/database.php`):
 *    - `connection` (`central_billing`, role `cp_runtime` `NOBYPASSRLS`): 0 direct INSERT/UPDATE/DELETE on the 21
 *      protected ledger tables; posts exclusively via the 28 `SECURITY DEFINER` `LedgerPrivileges::ROUTINES`.
 *    - `outbox.maintenance_connection` (`central_billing_maintenance`, role `cp_maintenance`): isolated outbox
 *      pruning & partition maintenance without widening `cp_runtime` privileges.
 * 3. 8-Group PG 19 RLS: `ENABLE ROW LEVEL SECURITY` STRICTLY WITHOUT `FORCE` on all 152 post-`PR-2` (151 baseline) `billium_*` tables
 *    (so table-owning `cp_owner`/`cp_migrator` `SECURITY DEFINER` ledger routines execute cleanly) reading
 *    strictly native GUCs `billium.installation_ref`, `billium.seller_ref`, `billium.environment` (NEVER `app.billium_*`).
 * 4. `packman.schema.auto_load_migrations = false` (`S21`) MUST be set in `config/packman.php`.
 * 5. `billium-server` HTTP package is NOT installed; all Billing/AiFina surfaces route through `apps/control-plane`.
 */
return [
    // Connection #1: runtime role `cp_runtime` (`NOBYPASSRLS`, `search_path = billing, ext, pg_temp`).
    'connection' => env('BILLIUM_DB_CONNECTION', 'central_billing'),

    // Upstream P0.7 PR-0: target PG 19 schema across 29 baseline migrations (30 post-`PR-2`), `LockSet`, `OnlineDdl`, and `LedgerPrivileges`.
    'schema' => env('BILLIUM_DB_SCHEMA', 'billing'),

    'installation_ref' => env('BILLIUM_INSTALLATION_REF', 'flexcrm-prod'),

    'runner' => [
        'max_attempts' => (int) env('BILLIUM_RUNNER_MAX_ATTEMPTS', 3),
        'root_deadline_ms' => (int) env('BILLIUM_RUNNER_ROOT_DEADLINE_MS', 30000),
    ],

    'financial_session' => [
        'seal_lock_timeout_ms' => (int) env('BILLIUM_SEAL_LOCK_TIMEOUT_MS', 5000),
    ],

    'idempotency' => [
        'lock_timeout_ms' => (int) env('BILLIUM_IDEMPOTENCY_LOCK_TIMEOUT_MS', 5000),
    ],

    'outbox' => [
        'relay_batch' => (int) env('BILLIUM_OUTBOX_RELAY_BATCH', 100),
        'claim_seconds' => (int) env('BILLIUM_OUTBOX_CLAIM_SECONDS', 60),
        'retention_floor_seconds' => env('BILLIUM_OUTBOX_RETENTION_FLOOR_SECONDS') !== null
            ? (int) env('BILLIUM_OUTBOX_RETENTION_FLOOR_SECONDS')
            : 2_592_000, // 30-day minimum floor before pruning (null refuses pruning)
        'delivery_backoff_seconds' => (int) env('BILLIUM_OUTBOX_DELIVERY_BACKOFF_SECONDS', 5),
        'delivery_budget' => (int) env('BILLIUM_OUTBOX_DELIVERY_BUDGET', 10),
        // Connection #2: dedicated `cp_maintenance` role for outbox pruning without expanding `cp_runtime` grants.
        'maintenance_connection' => env('BILLIUM_OUTBOX_MAINTENANCE_CONNECTION', 'central_billing_maintenance'),
    ],

    'feed' => [
        'bootstrap_lease_seconds' => (int) env('BILLIUM_FEED_BOOTSTRAP_LEASE_SECONDS', 60),
        // Host-provisioned key independent of copied DB state (`/run/secrets/control-plane/billium_feed_signing_key`).
        'signing_key' => env('BILLIUM_FEED_SIGNING_KEY'),
    ],

    'inbox' => [
        'retry_backoff_seconds' => (int) env('BILLIUM_INBOX_RETRY_BACKOFF_SECONDS', 5),
        'retry_budget' => (int) env('BILLIUM_INBOX_RETRY_BUDGET', 10),
    ],

    'runtime_role' => [
        // Verifies least-privilege grants for `cp_runtime` across `billing.billium_*` and 28 `LedgerPrivileges::ROUTINES`.
        'preflight' => (bool) env('BILLIUM_RUNTIME_ROLE_PREFLIGHT', true),
    ],

    'ledger' => [
        'refund_reconcile_after_seconds' => (int) env('BILLIUM_REFUND_RECONCILE_AFTER_SECONDS', 3600),
    ],

    'modules' => [
        // Sole SaaS recurring engine (`billium-schedule`); `commerz-subscriptions` is strictly banned in control-plane.
        'composition' => 'standalone-billium',
        'enabled' => [
            'platform',
            'ledger',
            'usage',
            'rating',
            'schedule',
            'documents',
            'execution',
            'collection',
        ],
    ],

    'usage' => [
        'enabled' => true,
    ],

    'rating' => [
        'enabled' => true,
    ],

    'schedule' => [
        'enabled' => true,
    ],

    'documents' => [
        'enabled' => true,
    ],

    'collection' => [
        'enabled' => true,
    ],

    'execution' => [
        'release_evidence_ref' => env('BILLIUM_RELEASE_EVIDENCE_REF', 'flexcrm:phase-08:p8.2'),
        'retention_policy_ref' => env('BILLIUM_RETENTION_POLICY_REF', 'flexcrm:402fz:reporting-year-plus-5y-exclusive-midnight'),
        // Fail-closed default: external PSP/KKT/EDO side effects stay disabled until live admission token & cutover.
        'outgoing_enabled' => (bool) env('BILLIUM_EXECUTION_OUTGOING_ENABLED', false),
    ],
];

/*
|--------------------------------------------------------------------------
| Companion Host Config: `apps/control-plane/config/flexcrm_billing_host.php`
| (Kept separate from `config/billium.php` so `BilliumOptions::TOP_KEYS` passes!)
|--------------------------------------------------------------------------
|
| return [
|     // Billium runtime environment GUC (`billium.environment`): strictly `'test'` or `'live'`.
|     'environment' => env('BILLIUM_ENVIRONMENT', 'test'), // 'test' | 'live'
|
|     // External `FinancialAdmissionToken` (TTL <= 300s, rotated every 120s) mounted as a directory secret
|     // outside PostgreSQL so PITR restores / staging clones can NEVER trigger live PSP/KKT/EDO side effects.
|     'financial_admission_token' => [
|         'secret_dir' => env('BILLIUM_ADMISSION_SECRET_DIR', '/run/secrets/control-plane/billium-admission'),
|         'token_file' => 'admission.token.json',
|         'max_ttl_seconds' => 300,
|         'rotation_interval_seconds' => 120,
|     ],
|
|     // Native Billium 8-group RLS posture (ENABLE strictly WITHOUT FORCE; NEVER `app.billium_*` GUCs!).
|     'rls' => [
|         'enable_without_force' => true,
|         'gucs' => ['billium.installation_ref', 'billium.seller_ref', 'billium.environment'],
|     ],
|
|     // RU Statutory Billing 2026+ (`ADR-062`, 0 float — `brick/math ^1.0` + `ext-bcmath`, `ROUND_HALF_UP`):
|     'tax_ru_2026' => [
|         'effective_from' => '2026-01-01',
|         'law_ref' => '425-FZ',
|         'vat_standard_bps' => 2200,            // 22% base VAT from 2026-01-01 (FFD 1.2 tags 1199 = 11 / 12)
|         'vat_inclusive_fraction' => '22/122',
|         'usn_exempt_threshold_minor' => '2000000000', // 20M RUB freeze 2026-2029 (228-FZ), string minor kopeks
|         'usn_special_rates_bps' => [500, 700],        // 5% (5/105) & 7% (7/107) with 76.AV advance VAT deduction
|         'ffd_version' => '1.2',                       // Tag 1209 = 4 (FFD 1.05/1.1 banned)
|         'upd_format' => '5.03',
|         'upd_row_5b_effective_from' => '2026-04-01',
|         // Two separate adapters required by incompatible Billium port signatures (`ADR-062`):
|         'tax_snapshot_adapter' => \SaasBilling\Infrastructure\Tax\RuBillingTaxSnapshotAdapter::class,
|         'document_tax_snapshot_adapter' => \SaasBilling\Infrastructure\Tax\RuDocumentTaxSnapshotAdapter::class,
|         // `ProviderAbsenceVerifier` lookup windows strictly UTC microsecond precision (`timestamptz(6)`).
|         'absence_verifier_timezone' => 'UTC',
|     ],
|
|     // Clean AiFina GL boundary (`ADR-065`): `billium.accounting.fact.v1`, 5 categories / 10 kinds, `fact:<kind>:<32-hex>`.
|     'aifina_export' => [
|         'envelope_schema' => 'billium.accounting.fact.v1',
|         'cursors_table' => 'billing.cp_aifina_export_cursors',
|         'reconciliation_table' => 'billing.cp_aifina_reconciliation_runs',
|     ],
| ];
*/
