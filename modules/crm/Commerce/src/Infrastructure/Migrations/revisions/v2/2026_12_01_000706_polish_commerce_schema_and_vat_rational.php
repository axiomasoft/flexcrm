<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'contract';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'commerce';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS commerce AUTHORIZATION crm_core_owner;

            CREATE TABLE IF NOT EXISTS commerce.quotes (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                deal_id uuid NULL,
                quote_number text NOT NULL,
                status text NOT NULL CHECK (status IN ('draft', 'staged', 'submitted', 'approved', 'converted', 'cancelled')),
                shipment_tax_date date NOT NULL,
                currency char(3) NOT NULL DEFAULT 'RUB',
                total_net_minor bigint NOT NULL CHECK (total_net_minor >= 0),
                total_vat_minor bigint NOT NULL CHECK (total_vat_minor >= 0),
                total_gross_minor bigint NOT NULL CHECK (total_gross_minor = total_net_minor + total_vat_minor),
                commerz_quote_ref text NULL,
                version bigint NOT NULL DEFAULT 1,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, quote_number)
            );

            CREATE TABLE IF NOT EXISTS commerce.quote_line_items (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                quote_id uuid NOT NULL REFERENCES commerce.quotes(id) ON DELETE CASCADE,
                line_no integer NOT NULL CHECK (line_no >= 1),
                product_ref text NOT NULL,
                title text NOT NULL,
                sku text NULL,
                qty_fixed6 numeric(18,6) NOT NULL CHECK (qty_fixed6 > 0),
                unit_minor bigint NOT NULL CHECK (unit_minor >= 0),
                line_discount_minor bigint NOT NULL DEFAULT 0 CHECK (line_discount_minor >= 0),
                vat_rate_num smallint NOT NULL CHECK (vat_rate_num >= 0),
                vat_rate_den smallint NOT NULL CHECK (vat_rate_den > 0),
                net_minor bigint NOT NULL CHECK (net_minor >= 0),
                vat_minor bigint NOT NULL CHECK (vat_minor >= 0),
                gross_minor bigint NOT NULL CHECK (gross_minor = net_minor + vat_minor),
                UNIQUE (quote_id, line_no)
            );

            CREATE TABLE IF NOT EXISTS commerce.orders (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                deal_id uuid NULL,
                quote_id uuid NULL,
                order_number text NOT NULL,
                status text NOT NULL CHECK (status IN ('draft', 'quoted', 'issued', 'paid', 'cancelled', 'refunded')),
                shipment_tax_date date NOT NULL,
                currency char(3) NOT NULL DEFAULT 'RUB',
                total_net_minor bigint NOT NULL CHECK (total_net_minor >= 0),
                total_vat_minor bigint NOT NULL CHECK (total_vat_minor >= 0),
                total_gross_minor bigint NOT NULL CHECK (total_gross_minor = total_net_minor + total_vat_minor),
                commerz_order_ref text NULL,
                version bigint NOT NULL DEFAULT 1,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, order_number)
            );

            CREATE TABLE IF NOT EXISTS commerce.invoices (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                order_id uuid NOT NULL REFERENCES commerce.orders(id) ON DELETE RESTRICT,
                invoice_number text NOT NULL,
                status text NOT NULL CHECK (status IN ('draft', 'issued', 'paid', 'cancelled')),
                shipment_tax_date date NOT NULL,
                currency char(3) NOT NULL DEFAULT 'RUB',
                total_net_minor bigint NOT NULL CHECK (total_net_minor >= 0),
                total_vat_minor bigint NOT NULL CHECK (total_vat_minor >= 0),
                total_gross_minor bigint NOT NULL CHECK (total_gross_minor = total_net_minor + total_vat_minor),
                pdf_file_node_id uuid NULL,
                issued_at timestamptz NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, invoice_number)
            );

            CREATE TABLE IF NOT EXISTS commerce.subscriptions (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                customer_ref text NOT NULL,
                plan_code text NOT NULL,
                status text NOT NULL CHECK (status IN ('active', 'paused', 'cancelled', 'past_due')),
                billing_cycle text NOT NULL CHECK (billing_cycle IN ('monthly', 'quarterly', 'annual')),
                amount_minor bigint NOT NULL CHECK (amount_minor >= 0),
                currency char(3) NOT NULL DEFAULT 'RUB',
                next_billing_date date NOT NULL,
                commerz_subscription_ref text NULL,
                version bigint NOT NULL DEFAULT 1,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );

            DO $$
            BEGIN
                -- The pinned Commerz line stores tax_lines. Older hosts also carried
                -- scalar VAT and amount columns. Enforce each contract wherever present.
                IF EXISTS (SELECT FROM pg_catalog.pg_attribute
                            WHERE attrelid = pg_catalog.to_regclass('commerce.cmz_order_lines')
                              AND NOT attisdropped AND attname IN ('vat_rate_den', 'vat_rate_num')) THEN
                    ALTER TABLE commerce.cmz_order_lines
                        DROP CONSTRAINT IF EXISTS cmz_order_lines_vat_rational_chk;
                    ALTER TABLE commerce.cmz_order_lines
                        ADD CONSTRAINT cmz_order_lines_vat_rational_chk
                        CHECK (vat_rate_den > 0 AND vat_rate_num >= 0);
                END IF;
                IF EXISTS (SELECT FROM pg_catalog.pg_attribute
                            WHERE attrelid = pg_catalog.to_regclass('commerce.cmz_order_lines')
                              AND NOT attisdropped AND attname IN ('net_minor', 'vat_minor', 'gross_minor')) THEN
                    ALTER TABLE commerce.cmz_order_lines
                        DROP CONSTRAINT IF EXISTS cmz_order_lines_money_invariant_chk;
                    ALTER TABLE commerce.cmz_order_lines
                        ADD CONSTRAINT cmz_order_lines_money_invariant_chk
                        CHECK (net_minor + vat_minor = gross_minor);
                END IF;
            END $$;
            SQL);

        $accountExpr = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id');
        $companyExpr = RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.active_company_id', 'flexcrm.company_id');
        $visibleExpr = RlsPolicyBuilder::gucUuidArrayExpr('flexcrm.visible_company_ids');

        $readScope = "{$accountExpr} IS NOT NULL AND company_id = ANY ({$visibleExpr})";
        $writeScope = "{$accountExpr} IS NOT NULL AND company_id = {$companyExpr} AND company_id = ANY ({$visibleExpr})";

        foreach (['quotes', 'quote_line_items', 'orders', 'invoices', 'subscriptions'] as $table) {
            $rls->forTable($table)
                ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
                ->withMaintenanceRole('crm_core_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->allowDelete($table === 'quote_line_items')
                ->withCustomPredicates(
                    select: $readScope,
                    insert: $writeScope,
                    updateUsing: $writeScope,
                    updateCheck: $writeScope,
                    delete: $writeScope,
                )
                ->applyToTable();

            $db->unprepared("GRANT SELECT ON TABLE commerce.{$table} TO flexcrm_archiver, flexcrm_replicator;");
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS
                commerce.subscriptions,
                commerce.invoices,
                commerce.orders,
                commerce.quote_line_items,
                commerce.quotes;
            SQL);
    }
};
