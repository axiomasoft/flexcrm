<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'control_plane';

    public function up(): void
    {
        $db = $this->asOwner();
        $db->unprepared(<<<'SQL'
            CREATE TABLE billing.cmz_cart_placements (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                cart_id uuid NOT NULL,
                buyer_id uuid NOT NULL,
                input_digest text NOT NULL,
                currency text NOT NULL CHECK (currency = 'RUB'),
                total_minor bigint NOT NULL CHECK (total_minor > 0),
                UNIQUE (buyer_id, cart_id),
                UNIQUE (cart_id, id, buyer_id)
            );
            CREATE TABLE billing.cmz_order_groups (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                cart_id uuid NOT NULL,
                placement_id uuid NOT NULL,
                buyer_id uuid NOT NULL,
                UNIQUE (cart_id, placement_id),
                UNIQUE (id, cart_id, placement_id, buyer_id),
                FOREIGN KEY (cart_id, placement_id, buyer_id)
                    REFERENCES billing.cmz_cart_placements (cart_id, id, buyer_id)
                    DEFERRABLE INITIALLY DEFERRED
            );
            CREATE TABLE billing.cmz_orders (
                id uuid PRIMARY KEY,
                cart_id uuid NOT NULL,
                placement_id uuid NOT NULL,
                order_group_id uuid NOT NULL,
                buyer_id uuid NOT NULL,
                seller_ref text NOT NULL CHECK (seller_ref <> ''),
                currency text NOT NULL CHECK (currency = 'RUB'),
                total_minor bigint NOT NULL CHECK (total_minor > 0),
                status text NOT NULL DEFAULT 'placed',
                buyer_ciphertext text NOT NULL,
                buyer_email_index text NOT NULL,
                buyer_phone_index text,
                UNIQUE (cart_id, placement_id, seller_ref),
                FOREIGN KEY (order_group_id, cart_id, placement_id, buyer_id)
                    REFERENCES billing.cmz_order_groups (id, cart_id, placement_id, buyer_id)
                    DEFERRABLE INITIALLY DEFERRED
            );
            CREATE INDEX cmz_orders_email_index ON billing.cmz_orders (seller_ref, buyer_email_index);
            CREATE INDEX cmz_orders_phone_index ON billing.cmz_orders (seller_ref, buyer_phone_index);
            CREATE TABLE billing.cmz_order_events (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                order_id uuid NOT NULL REFERENCES billing.cmz_orders (id),
                type text NOT NULL,
                data jsonb NOT NULL,
                occurred_at timestamptz NOT NULL
            );
            CREATE UNIQUE INDEX cmz_order_paid_once ON billing.cmz_order_events (order_id)
                WHERE type = 'payment_state_changed' AND data ->> 'to' = 'paid';
            CREATE TABLE billing.cmz_fiscal_lines (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                order_id uuid NOT NULL REFERENCES billing.cmz_orders (id),
                amount_minor bigint NOT NULL CHECK (amount_minor > 0),
                tax_point jsonb NOT NULL CHECK (jsonb_typeof(tax_point) = 'object' AND tax_point <> '{}'::jsonb)
            );
            CREATE TABLE billing.cmz_refunds (
                id uuid PRIMARY KEY,
                order_id uuid NOT NULL REFERENCES billing.cmz_orders (id),
                space_id uuid NOT NULL,
                pool_id uuid NOT NULL,
                grant_id uuid NOT NULL,
                freeze_id uuid NOT NULL,
                provider_reference text NOT NULL UNIQUE,
                binding_digest text NOT NULL,
                amount_minor bigint NOT NULL CHECK (amount_minor > 0),
                lines jsonb NOT NULL,
                paid_at timestamptz NOT NULL,
                dispatched_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                state text NOT NULL CHECK (state IN ('unknown', 'succeeded', 'failed', 'absent'))
            );
            CREATE INDEX cmz_refunds_order ON billing.cmz_refunds (order_id);
            CREATE TABLE billing.cmz_billing_intents (
                kind text NOT NULL CHECK (kind IN ('invoice', 'upd_503', 'activation', 'refund_receipt', 'ukd')),
                operation_id uuid NOT NULL,
                order_id uuid NOT NULL REFERENCES billing.cmz_orders (id),
                payload jsonb NOT NULL,
                PRIMARY KEY (kind, operation_id)
            );

            ALTER TABLE billing.cmz_cart_placements ENABLE ROW LEVEL SECURITY;
            ALTER TABLE billing.cmz_order_groups ENABLE ROW LEVEL SECURITY;
            ALTER TABLE billing.cmz_orders ENABLE ROW LEVEL SECURITY;
            ALTER TABLE billing.cmz_billing_intents ENABLE ROW LEVEL SECURITY;

            CREATE POLICY cmz_cart_placements_select ON billing.cmz_cart_placements AS PERMISSIVE FOR SELECT TO cp_runtime
                USING (buyer_id::text = (SELECT NULLIF(pg_catalog.current_setting('commerz.buyer_id', true), '')));
            CREATE POLICY cmz_cart_placements_insert ON billing.cmz_cart_placements AS PERMISSIVE FOR INSERT TO cp_runtime
                WITH CHECK (buyer_id::text = (SELECT NULLIF(pg_catalog.current_setting('commerz.buyer_id', true), '')));
            CREATE POLICY cmz_cart_placements_update ON billing.cmz_cart_placements AS PERMISSIVE FOR UPDATE TO cp_runtime
                USING (false) WITH CHECK (false);
            CREATE POLICY cmz_cart_placements_delete ON billing.cmz_cart_placements AS PERMISSIVE FOR DELETE TO cp_runtime
                USING (false);
            CREATE POLICY cmz_cart_placements_maint ON billing.cmz_cart_placements AS PERMISSIVE FOR ALL TO cp_maintenance
                USING (true) WITH CHECK (true);

            CREATE POLICY cmz_order_groups_select ON billing.cmz_order_groups AS PERMISSIVE FOR SELECT TO cp_runtime
                USING (buyer_id::text = (SELECT NULLIF(pg_catalog.current_setting('commerz.buyer_id', true), '')));
            CREATE POLICY cmz_order_groups_insert ON billing.cmz_order_groups AS PERMISSIVE FOR INSERT TO cp_runtime
                WITH CHECK (buyer_id::text = (SELECT NULLIF(pg_catalog.current_setting('commerz.buyer_id', true), '')));
            CREATE POLICY cmz_order_groups_update ON billing.cmz_order_groups AS PERMISSIVE FOR UPDATE TO cp_runtime
                USING (false) WITH CHECK (false);
            CREATE POLICY cmz_order_groups_delete ON billing.cmz_order_groups AS PERMISSIVE FOR DELETE TO cp_runtime
                USING (false);
            CREATE POLICY cmz_order_groups_maint ON billing.cmz_order_groups AS PERMISSIVE FOR ALL TO cp_maintenance
                USING (true) WITH CHECK (true);

            CREATE POLICY cmz_orders_buyer_select ON billing.cmz_orders AS PERMISSIVE FOR SELECT TO cp_runtime
                USING (buyer_id::text = (SELECT NULLIF(pg_catalog.current_setting('commerz.buyer_id', true), '')));
            CREATE POLICY cmz_orders_buyer_insert ON billing.cmz_orders AS PERMISSIVE FOR INSERT TO cp_runtime
                WITH CHECK (buyer_id::text = (SELECT NULLIF(pg_catalog.current_setting('commerz.buyer_id', true), '')));
            CREATE POLICY cmz_orders_worker_select ON billing.cmz_orders AS PERMISSIVE FOR SELECT TO cp_worker
                USING (seller_ref = (SELECT NULLIF(pg_catalog.current_setting('billium.seller_ref', true), '')));
            CREATE POLICY cmz_orders_worker_update ON billing.cmz_orders AS PERMISSIVE FOR UPDATE TO cp_worker
                USING (seller_ref = (SELECT NULLIF(pg_catalog.current_setting('billium.seller_ref', true), '')))
                WITH CHECK (seller_ref = (SELECT NULLIF(pg_catalog.current_setting('billium.seller_ref', true), '')));
            CREATE POLICY cmz_orders_delete ON billing.cmz_orders AS PERMISSIVE FOR DELETE TO cp_runtime, cp_worker
                USING (false);
            CREATE POLICY cmz_orders_maint ON billing.cmz_orders AS PERMISSIVE FOR ALL TO cp_maintenance
                USING (true) WITH CHECK (true);

            CREATE POLICY cmz_billing_intents_select ON billing.cmz_billing_intents AS PERMISSIVE FOR SELECT TO cp_runtime, cp_worker
                USING (order_id IN (SELECT id FROM billing.cmz_orders));
            CREATE POLICY cmz_billing_intents_insert ON billing.cmz_billing_intents AS PERMISSIVE FOR INSERT TO cp_runtime, cp_worker
                WITH CHECK (order_id IN (SELECT id FROM billing.cmz_orders));
            CREATE POLICY cmz_billing_intents_update ON billing.cmz_billing_intents AS PERMISSIVE FOR UPDATE TO cp_runtime, cp_worker
                USING (false) WITH CHECK (false);
            CREATE POLICY cmz_billing_intents_delete ON billing.cmz_billing_intents AS PERMISSIVE FOR DELETE TO cp_runtime, cp_worker
                USING (false);
            CREATE POLICY cmz_billing_intents_maint ON billing.cmz_billing_intents AS PERMISSIVE FOR ALL TO cp_maintenance
                USING (true) WITH CHECK (true);

            REVOKE ALL ON billing.cmz_cart_placements, billing.cmz_order_groups, billing.cmz_orders,
                billing.cmz_order_events, billing.cmz_fiscal_lines, billing.cmz_refunds,
                billing.cmz_billing_intents FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON billing.cmz_cart_placements, billing.cmz_order_groups,
                billing.cmz_orders, billing.cmz_order_events, billing.cmz_fiscal_lines, billing.cmz_refunds,
                billing.cmz_billing_intents TO cp_maintenance;
            GRANT SELECT, INSERT ON billing.cmz_cart_placements, billing.cmz_order_groups,
                billing.cmz_orders, billing.cmz_billing_intents TO cp_runtime;
            GRANT SELECT ON billing.cmz_orders, billing.cmz_order_events, billing.cmz_fiscal_lines,
                billing.cmz_refunds, billing.cmz_billing_intents TO cp_worker;
            GRANT UPDATE (status) ON billing.cmz_orders TO cp_worker;
            GRANT INSERT ON billing.cmz_order_events, billing.cmz_fiscal_lines, billing.cmz_refunds,
                billing.cmz_billing_intents TO cp_worker;
            GRANT UPDATE (state) ON billing.cmz_refunds TO cp_worker;
            SQL);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        $this->asOwner()->statement(<<<'SQL'
            DROP TABLE billing.cmz_billing_intents, billing.cmz_refunds, billing.cmz_fiscal_lines,
                billing.cmz_order_events, billing.cmz_orders, billing.cmz_order_groups, billing.cmz_cart_placements
            SQL);
    }

    private function asOwner(): Connection
    {
        $db = DB::connection($this->getConnection());
        if ($db->pretending() || $db->transactionLevel() !== 1 || $db->getDriverName() !== 'pgsql'
            || $db->scalar(<<<'SQL'
                SELECT pg_catalog.current_database() = ?
                    AND pg_catalog.current_setting('server_version_num')::integer / 10000 = 19
                    AND session_user = 'cp_migrator'
                    AND pg_catalog.pg_has_role(session_user, 'cp_owner', 'MEMBER')
                    AND pg_catalog.to_regclass('public.tenant_binding') IS NULL
                SQL, [$db->getDatabaseName()], false) !== true) {
            throw new RuntimeException('Central storefront require a PostgreSQL 19 control-plane migration as cp_migrator.');
        }
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = pg_catalog, pg_temp;
            SQL);

        return $db;
    }
};
