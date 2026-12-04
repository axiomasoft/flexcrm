<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\MigrationSession;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__, 4).'/modules/central/Entitlements/src/Infrastructure/Database/MigrationSession.php';

/**
 * E6.5 — Plane 1 Control Plane DDL (`flexcrm_control`):
 * - `entitlements.cp_pricing_quotes` (15-min locked quotes, `quote_jcs_hash char(64)`, zero floats)
 * - `billing.billium_ar_invoices`, `billing.billium_subledger_outbox`, `billing.cp_fiscal_edo_documents`
 *   + `ENABLE + FORCE ROW LEVEL SECURITY` across `billing.billium_*`
 * - `ai_metering.ai_credit_accounts`, `ai_metering.ai_credit_reservations`, `ai_metering.ai_usage_receipts`
 * - 4 per-command `InitPlan` RLS policies via `RlsPolicyBuilder` and strict `rolbypassrls = false` verification for `cp_runtime` / `cp_worker` (`S07`, `S08`, `S21`).
 */
return new class extends Migration
{
    protected $connection = 'control_plane';

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        if ($db instanceof Connection) {
            MigrationSession::enter($db);
        }

        $this->upControlPlane($db);

        $db->unprepared('RESET ROLE;');
    }

    public function down(): void
    {
        $connection = $this->getConnection() ?? 'control_plane';
        MigrationDownGuard::assertAllowed($connection);
        $db = DB::connection($connection);
        if ($db instanceof Connection) {
            MigrationSession::enter($db);
        }

        $this->downControlPlane($db);

        $db->unprepared('RESET ROLE;');
    }

    public function upControlPlane(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS entitlements;
            CREATE SCHEMA IF NOT EXISTS billing;
            CREATE SCHEMA IF NOT EXISTS ai_metering;
            CREATE SCHEMA IF NOT EXISTS ext;

            DO $$
            BEGIN
                IF EXISTS (
                    SELECT 1
                      FROM pg_catalog.pg_roles
                     WHERE rolname IN ('cp_runtime', 'cp_worker')
                       AND rolbypassrls = true
                ) THEN
                    RAISE EXCEPTION 'S08 violation: cp_runtime and cp_worker must never hold row-security bypass privilege';
                END IF;
            END $$;

            GRANT USAGE ON SCHEMA entitlements, billing, ai_metering TO cp_runtime, cp_worker, cp_maintenance;

            CREATE TABLE IF NOT EXISTS entitlements.cp_pricing_quotes (
                id                  uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id          uuid        NOT NULL,
                catalog_version_id  uuid        NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE RESTRICT,
                base_revision_id    uuid        NULL,
                quote_jcs_hash      char(64)    NOT NULL CHECK (quote_jcs_hash ~ '^[0-9a-f]{64}$'),
                currency            char(3)     NOT NULL DEFAULT 'RUB',
                billing_cycle       text        NOT NULL DEFAULT 'monthly' CHECK (billing_cycle IN ('monthly', 'quarterly', 'annual')),
                tax_regime          text        NOT NULL DEFAULT 'vat_22' CHECK (tax_regime IN (
                    'vat_exempt_149_2_26', 'vat_22', 'vat_0', 'usn_no_vat', 'usn_vat_5', 'usn_vat_7'
                )),
                status              text        NOT NULL DEFAULT 'locked' CHECK (status IN ('locked', 'consumed', 'expired', 'voided')),
                proration_anchor_at timestamptz NULL,
                effective_at        timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                subtotal_net_minor  bigint      NOT NULL DEFAULT 0,
                discount_minor      bigint      NOT NULL DEFAULT 0,
                proration_net_minor bigint      NOT NULL DEFAULT 0,
                total_net_minor     bigint      NOT NULL,
                vat_minor           bigint      NOT NULL DEFAULT 0,
                total_vat_minor     bigint      NOT NULL DEFAULT 0,
                total_gross_minor   bigint      NOT NULL,
                total_payable_minor bigint      NOT NULL DEFAULT 0,
                payload             jsonb       NOT NULL DEFAULT '{}'::jsonb,
                request_payload     jsonb       NOT NULL DEFAULT '{}'::jsonb,
                breakdown_payload   jsonb       NOT NULL DEFAULT '{}'::jsonb,
                expires_at          timestamptz NOT NULL,
                consumed_at         timestamptz NULL,
                consumed_invoice_id uuid        NULL,
                created_at          timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CONSTRAINT chk_cp_pricing_quotes_zero_drift CHECK (total_net_minor + total_vat_minor = total_gross_minor)
            );
            CREATE INDEX IF NOT EXISTS idx_cp_pricing_quotes_account
                ON entitlements.cp_pricing_quotes (account_id, status, expires_at);

            CREATE TABLE IF NOT EXISTS billing.billium_ar_invoices (
                id                     uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id             uuid        NOT NULL,
                seller_ref             text        NOT NULL DEFAULT 'flexcrm',
                environment            text        NOT NULL DEFAULT 'live' CHECK (environment IN ('test', 'live')),
                quote_id               uuid        NULL,
                slot_key               text        NULL,
                assignment_revision_id uuid        NULL,
                currency               char(3)     NOT NULL DEFAULT 'RUB',
                status                 text        NOT NULL DEFAULT 'pending' CHECK (status IN (
                    'pending', 'unpaid', 'net_terms_accepted', 'settled', 'overdue', 'void', 'refunded'
                )),
                buyer_kind             text        NOT NULL DEFAULT 'b2b' CHECK (buyer_kind IN ('b2b', 'b2c')),
                payment_method         text        NOT NULL DEFAULT 'bank_wire' CHECK (payment_method IN ('bank_wire', 'card', 'sbp')),
                total_net_minor        bigint      NOT NULL,
                total_vat_minor        bigint      NOT NULL,
                total_gross_minor      bigint      NOT NULL,
                lines_json             jsonb       NOT NULL DEFAULT '[]'::jsonb,
                due_at                 timestamptz NULL,
                settled_at             timestamptz NULL,
                voided_at              timestamptz NULL,
                created_at             timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CONSTRAINT chk_billium_ar_invoices_zero_drift CHECK (total_net_minor + total_vat_minor = total_gross_minor)
            );
            CREATE INDEX IF NOT EXISTS idx_billium_ar_invoices_account
                ON billing.billium_ar_invoices (account_id, status);

            CREATE TABLE IF NOT EXISTS billing.billium_subledger_outbox (
                id                           uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id                   uuid        NOT NULL,
                seller_ref                   text        NOT NULL DEFAULT 'flexcrm',
                environment                  text        NOT NULL DEFAULT 'live',
                invoice_id                   uuid        NOT NULL,
                operation_id                 text        NOT NULL,
                event_type                   text        NOT NULL CHECK (event_type = 'billing.subledger.journal_ready.v1'),
                payload_jcs                  jsonb       NOT NULL,
                payload_sha256               char(64)    NOT NULL CHECK (payload_sha256 ~ '^[0-9a-f]{64}$'),
                ratable_lines_count          integer     NOT NULL DEFAULT 0 CHECK (ratable_lines_count >= 0),
                upon_consumption_lines_count integer     NOT NULL DEFAULT 0 CHECK (upon_consumption_lines_count >= 0),
                total_net_minor              bigint      NOT NULL,
                total_vat_minor              bigint      NOT NULL,
                total_gross_minor            bigint      NOT NULL,
                delivery_state               text        NOT NULL DEFAULT 'pending' CHECK (delivery_state IN ('pending', 'fenced', 'delivered', 'uncertain')),
                fenced_worker_id             text        NULL,
                fenced_until                 timestamptz NULL,
                occurred_at                  timestamptz NOT NULL,
                created_at                   timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (account_id, operation_id)
            );
            CREATE INDEX IF NOT EXISTS idx_billium_subledger_outbox_pending
                ON billing.billium_subledger_outbox (delivery_state, created_at)
                WHERE delivery_state IN ('pending', 'uncertain');

            CREATE TABLE IF NOT EXISTS billing.cp_fiscal_edo_documents (
                id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id       uuid        NOT NULL,
                invoice_id       uuid        NOT NULL,
                document_kind    text        NOT NULL CHECK (document_kind IN ('upd_503', 'ukd_502', 'ukd_502_refund')),
                format_version   text        NOT NULL CHECK (format_version IN ('5.03', '5.02')),
                edo_status       smallint    NULL CHECK (edo_status IS NULL OR edo_status IN (1, 2)),
                kkt_receipt_json jsonb       NULL,
                edo_payload_json jsonb       NOT NULL,
                issued_at        timestamptz NOT NULL,
                created_at       timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX IF NOT EXISTS idx_cp_fiscal_edo_documents_account
                ON billing.cp_fiscal_edo_documents (account_id, invoice_id);

            CREATE TABLE IF NOT EXISTS ai_metering.ai_credit_accounts (
                account_id              uuid        PRIMARY KEY,
                granted_minor           bigint      NOT NULL DEFAULT 0 CHECK (granted_minor >= 0),
                reserved_minor          bigint      NOT NULL DEFAULT 0 CHECK (reserved_minor >= 0),
                captured_minor          bigint      NOT NULL DEFAULT 0 CHECK (captured_minor >= 0),
                last_grant_operation_id text        NULL,
                last_invoice_id         uuid        NULL,
                updated_at              timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CONSTRAINT chk_ai_credit_accounts_conservation CHECK (granted_minor >= reserved_minor + captured_minor)
            );

            CREATE TABLE IF NOT EXISTS ai_metering.ai_credit_reservations (
                id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id       uuid        NOT NULL REFERENCES ai_metering.ai_credit_accounts(account_id) ON DELETE RESTRICT,
                operation_id     text        NOT NULL,
                model_id         text        NOT NULL,
                state            text        NOT NULL CHECK (state IN ('reserved', 'captured', 'released', 'expired')),
                reserved_minor   bigint      NOT NULL CHECK (reserved_minor > 0),
                captured_minor   bigint      NOT NULL DEFAULT 0 CHECK (captured_minor >= 0 AND captured_minor <= reserved_minor),
                input_tokens     integer     NOT NULL DEFAULT 0 CHECK (input_tokens >= 0),
                output_tokens    integer     NOT NULL DEFAULT 0 CHECK (output_tokens >= 0),
                receipt_sha256   char(64)    NULL CHECK (receipt_sha256 IS NULL OR receipt_sha256 ~ '^[0-9a-f]{64}$'),
                lease_expires_at timestamptz NOT NULL,
                updated_at       timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (account_id, operation_id)
            );
            CREATE INDEX IF NOT EXISTS idx_ai_credit_reservations_account_state
                ON ai_metering.ai_credit_reservations (account_id, state, lease_expires_at);

            CREATE TABLE IF NOT EXISTS ai_metering.ai_usage_receipts (
                id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id      uuid        NOT NULL,
                reservation_id  uuid        NOT NULL REFERENCES ai_metering.ai_credit_reservations(id) ON DELETE RESTRICT,
                operation_id    text        NOT NULL,
                receipt_sha256  char(64)    NOT NULL CHECK (receipt_sha256 ~ '^[0-9a-f]{64}$'),
                captured_minor  bigint      NOT NULL CHECK (captured_minor >= 0),
                payload_json    jsonb       NOT NULL DEFAULT '{}'::jsonb,
                recorded_at     timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (account_id, operation_id)
            );
            CREATE INDEX IF NOT EXISTS idx_ai_usage_receipts_account
                ON ai_metering.ai_usage_receipts (account_id, recorded_at DESC);
            SQL);

        $this->applyRlsPolicies($db);
    }

    public function downControlPlane(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS ai_metering.ai_usage_receipts;
            DROP TABLE IF EXISTS ai_metering.ai_credit_reservations;
            DROP TABLE IF EXISTS ai_metering.ai_credit_accounts;
            DROP TABLE IF EXISTS billing.cp_fiscal_edo_documents;
            DROP TABLE IF EXISTS billing.billium_subledger_outbox;
            DROP TABLE IF EXISTS billing.billium_ar_invoices;
            DROP TABLE IF EXISTS entitlements.cp_pricing_quotes;
            SQL);
    }

    private function applyRlsPolicies(ConnectionInterface $db): void
    {
        $entitlementsRls = new RlsPolicyBuilder($db, 'entitlements');
        $entitlementsRls->forTable('cp_pricing_quotes')
            ->forRuntimeRoles(['cp_runtime', 'cp_worker'])
            ->withMaintenanceRole('cp_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->allowDelete(false)
            ->applyToTable();

        $billingRls = new RlsPolicyBuilder($db, 'billing');
        foreach (['billium_ar_invoices', 'billium_subledger_outbox', 'cp_fiscal_edo_documents'] as $billingTable) {
            $billingRls->forTable($billingTable)
                ->forRuntimeRoles(['cp_runtime', 'cp_worker'])
                ->withMaintenanceRole('cp_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->accountScoped('account_id', 'flexcrm.account_id')
                ->allowDelete(false)
                ->applyToTable();
        }

        $aiMeteringRls = new RlsPolicyBuilder($db, 'ai_metering');
        foreach (['ai_credit_accounts', 'ai_credit_reservations'] as $aiTable) {
            $aiMeteringRls->forTable($aiTable)
                ->forRuntimeRoles(['cp_runtime', 'cp_worker'])
                ->withMaintenanceRole('cp_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->accountScoped('account_id', 'flexcrm.account_id')
                ->allowDelete(false)
                ->applyToTable();
        }

        $aiMeteringRls->forTable('ai_usage_receipts')
            ->forRuntimeRoles(['cp_runtime', 'cp_worker'])
            ->withMaintenanceRole('cp_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->appendOnlyWorm()
            ->applyToTable();

        // Enforce ENABLE + FORCE ROW LEVEL SECURITY across any pre-existing `billing.billium_*` vendor tables
        // while preserving `cp_owner` SECURITY DEFINER routine visibility.
        $db->unprepared(<<<'SQL'
            DO $$
            DECLARE
                rec record;
                owner_pol text;
            BEGIN
                FOR rec IN
                    SELECT c.relname
                      FROM pg_catalog.pg_class c
                      JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                     WHERE n.nspname = 'billing'
                       AND c.relkind IN ('r', 'p')
                       AND c.relname LIKE 'billium_%'
                       AND c.relname NOT IN ('billium_ar_invoices', 'billium_subledger_outbox')
                LOOP
                    EXECUTE pg_catalog.format('ALTER TABLE billing.%I ENABLE ROW LEVEL SECURITY', rec.relname);
                    EXECUTE pg_catalog.format('ALTER TABLE billing.%I FORCE ROW LEVEL SECURITY', rec.relname);
                    owner_pol := pg_catalog.left('rls_' || rec.relname, 56) || '_owner';
                    IF NOT EXISTS (
                        SELECT 1
                          FROM pg_catalog.pg_policies p
                         WHERE p.schemaname = 'billing'
                           AND p.tablename = rec.relname
                           AND p.policyname = owner_pol
                    ) AND EXISTS (
                        SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = 'cp_owner'
                    ) THEN
                        EXECUTE pg_catalog.format(
                            'CREATE POLICY %I ON billing.%I AS PERMISSIVE FOR ALL TO cp_owner USING (true) WITH CHECK (true)',
                            owner_pol,
                            rec.relname
                        );
                    END IF;
                END LOOP;
            END $$;
            SQL);
    }
};
