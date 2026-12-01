<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * Golden reference migration for `access.acc_seat_pool_caps` and `access.acc_app_seat_assignments` (`ADR-N20`, `ADR-N39`).
 * Enforces composite `(account_id, slot_key)` PK, 64-byte Ed25519 `custody_proof` bound to `pool_epoch`,
 * partial uniqueness on active/excess seats (allowing re-grant after revocation), and strict `account_id = GUC` InitPlan RLS.
 */
return new class extends FlexTenantMigration {
    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'access';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->statement(<<<'SQL'
            CREATE TABLE access.acc_seat_pool_caps (
                account_id         uuid NOT NULL,
                slot_key           text COLLATE "C" NOT NULL
                    CONSTRAINT ck_seat_pool_slot_key CHECK (slot_key ~ '^(plan:base|(app|addon|pack):[a-z][a-z0-9_]{1,47})$'),
                licensing_mode     text COLLATE "C" NOT NULL
                    CONSTRAINT ck_seat_pool_mode CHECK (licensing_mode IN ('per_seat_subset', 'per_seat_standalone', 'account_flat', 'hybrid_base_plus_seats', 'free', 'included_in_tariff')),
                purchased_seats    integer NOT NULL CHECK (purchased_seats >= 0),
                grace_excess_seats integer NOT NULL DEFAULT 0 CHECK (grace_excess_seats >= 0),
                assigned_seats     integer NOT NULL DEFAULT 0 CHECK (assigned_seats >= 0),
                pool_state         text COLLATE "C" NOT NULL DEFAULT 'active'
                    CONSTRAINT ck_seat_pool_state CHECK (pool_state IN ('active', 'grace_over_quota', 'over_quota_enforced', 'suspended_unpaid')),
                grace_ends_at      timestamptz NULL,
                pool_epoch         bigint NOT NULL DEFAULT 1 CHECK (pool_epoch >= 1),
                policy_epoch       bigint NOT NULL CHECK (policy_epoch >= 1),
                snapshot_revision  bigint NOT NULL CHECK (snapshot_revision >= 1),
                updated_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (account_id, slot_key),
                CONSTRAINT ck_pool_capacity CHECK (assigned_seats <= purchased_seats + grace_excess_seats)
            )
            SQL);

        $db->statement(<<<'SQL'
            CREATE TABLE access.acc_app_seat_assignments (
                id               uuid PRIMARY KEY DEFAULT uuidv7(),
                account_id       uuid NOT NULL,
                user_id          uuid NOT NULL,
                slot_key         text COLLATE "C" NOT NULL,
                allocation_id    uuid NOT NULL UNIQUE,
                seat_ordinal     integer NOT NULL CHECK (seat_ordinal >= 1),
                is_pinned        boolean NOT NULL DEFAULT false,
                status           text COLLATE "C" NOT NULL DEFAULT 'active'
                    CONSTRAINT ck_app_seat_status CHECK (status IN ('active', 'read_only_excess', 'revoked')),
                pool_epoch       bigint NOT NULL CHECK (pool_epoch >= 1),
                signing_kid      text COLLATE "C" NOT NULL,
                custody_proof    bytea NOT NULL CHECK (octet_length(custody_proof) = 64),
                assigned_by      uuid NOT NULL,
                assigned_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
                revoked_at       timestamptz NULL,
                FOREIGN KEY (account_id, slot_key) REFERENCES access.acc_seat_pool_caps (account_id, slot_key) ON DELETE RESTRICT
            )
            SQL);

        $db->statement("CREATE UNIQUE INDEX uq_acc_active_user_slot ON access.acc_app_seat_assignments (account_id, user_id, slot_key) WHERE status IN ('active', 'read_only_excess')");
        $db->statement("CREATE INDEX idx_app_seats_grace_rank ON access.acc_app_seat_assignments (account_id, slot_key, is_pinned DESC, seat_ordinal ASC, id ASC) WHERE status IN ('active', 'read_only_excess')");

        $acctExpr = $rls->gucUuidExpr('flexcrm.account_id');
        foreach (['acc_seat_pool_caps', 'acc_app_seat_assignments'] as $table) {
            $db->statement("ALTER TABLE access.{$table} ENABLE ROW LEVEL SECURITY");
            $db->statement("ALTER TABLE access.{$table} FORCE ROW LEVEL SECURITY");
            $db->statement("REVOKE ALL ON TABLE access.{$table} FROM PUBLIC");
            $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE access.{$table} TO crm_core_runtime, crm_core_worker");
            $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE access.{$table} TO crm_core_maintenance");
            $db->statement("CREATE POLICY {$table}_select_rls ON access.{$table} FOR SELECT USING (account_id = {$acctExpr})");
            $db->statement("CREATE POLICY {$table}_insert_rls ON access.{$table} FOR INSERT WITH CHECK (account_id = {$acctExpr})");
            $db->statement("CREATE POLICY {$table}_update_rls ON access.{$table} FOR UPDATE USING (account_id = {$acctExpr}) WITH CHECK (account_id = {$acctExpr})");
            $db->statement("CREATE POLICY {$table}_delete_rls ON access.{$table} FOR DELETE USING (account_id = {$acctExpr})");
            $db->statement("CREATE POLICY {$table}_maint_rls ON access.{$table} AS PERMISSIVE FOR ALL TO crm_core_maintenance USING (true) WITH CHECK (true)");
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->statement('DROP TABLE IF EXISTS access.acc_app_seat_assignments');
        $db->statement('DROP TABLE IF EXISTS access.acc_seat_pool_caps');
    }
};
