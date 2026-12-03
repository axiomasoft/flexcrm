<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E6.4 — Plane 2 single tenant seat registry (`CF-11`, `ADR-N20`, `ADR-N39`, `S08`):
 * Creates `access.acc_seat_pool_caps`, `access.acc_app_seat_assignments`, and
 * `access.acc_seat_mutation_outbox` with PostgreSQL 19 `ENABLE + FORCE ROW LEVEL SECURITY`
 * and 4 command-specific InitPlan policies bound to `flexcrm.account_id`.
 */
return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'access';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS access.acc_seat_pool_caps (
                account_id         uuid        NOT NULL,
                slot_key           text        COLLATE "C" NOT NULL
                    CONSTRAINT ck_acc_seat_pool_slot_key
                    CHECK (slot_key ~ '^(plan:base|(app|addon|pack):[a-z][a-z0-9_]{1,47})$'),
                edition_code       text        NOT NULL DEFAULT 'standard',
                licensing_mode     text        COLLATE "C" NOT NULL DEFAULT 'per_seat_subset'
                    CONSTRAINT ck_acc_seat_pool_licensing_mode
                    CHECK (licensing_mode IN (
                        'per_seat_subset', 'per_seat_standalone', 'account_flat',
                        'hybrid_base_plus_seats', 'free', 'included_in_tariff'
                    )),
                seat_dependency    text        COLLATE "C" NOT NULL
                    CONSTRAINT ck_acc_seat_pool_dependency
                    CHECK (seat_dependency IN ('requires_base_seat', 'standalone_external_allowed', 'none')),
                purchased_seats    integer     NOT NULL CHECK (purchased_seats >= 0),
                assigned_seats     integer     NOT NULL DEFAULT 0 CHECK (assigned_seats >= 0),
                grace_excess_seats integer     NOT NULL DEFAULT 0 CHECK (grace_excess_seats >= 0),
                pool_state         text        COLLATE "C" NOT NULL DEFAULT 'active'
                    CONSTRAINT ck_acc_seat_pool_state
                    CHECK (pool_state IN ('active', 'grace_over_quota', 'over_quota_enforced', 'suspended_unpaid')),
                grace_ends_at      timestamptz NULL,
                pool_epoch         bigint      NOT NULL DEFAULT 1 CHECK (pool_epoch >= 1),
                policy_epoch       bigint      NOT NULL DEFAULT 1 CHECK (policy_epoch >= 1),
                snapshot_revision  bigint      NOT NULL DEFAULT 1 CHECK (snapshot_revision >= 1),
                synced_at          timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (account_id, slot_key),
                CONSTRAINT ck_acc_seat_pool_capacity CHECK (assigned_seats <= purchased_seats + grace_excess_seats)
            );

            CREATE TABLE IF NOT EXISTS access.acc_app_seat_assignments (
                id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id       uuid        NOT NULL,
                cp_allocation_id uuid        NOT NULL,
                slot_key         text        COLLATE "C" NOT NULL
                    CONSTRAINT ck_acc_app_seat_slot_key
                    CHECK (slot_key ~ '^(plan:base|app:[a-z][a-z0-9_]{1,47})$'),
                user_id          uuid        NOT NULL,
                seat_ordinal     integer     NOT NULL CHECK (seat_ordinal >= 1),
                status           text        COLLATE "C" NOT NULL DEFAULT 'active'
                    CONSTRAINT ck_acc_app_seat_status
                    CHECK (status IN ('active', 'read_only_excess', 'revoked')),
                is_pinned        boolean     NOT NULL DEFAULT false,
                custody_proof    bytea       NOT NULL CHECK (pg_catalog.octet_length(custody_proof) = 64),
                signing_kid      text        COLLATE "C" NOT NULL,
                pool_epoch       bigint      NOT NULL CHECK (pool_epoch >= 1),
                assigned_by      uuid        NOT NULL,
                assigned_at      timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                revoked_at       timestamptz NULL,
                updated_at       timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CONSTRAINT uq_acc_app_seat_account_allocation UNIQUE (account_id, cp_allocation_id),
                FOREIGN KEY (account_id, slot_key)
                    REFERENCES access.acc_seat_pool_caps (account_id, slot_key)
                    ON DELETE RESTRICT
            );

            CREATE UNIQUE INDEX IF NOT EXISTS uq_acc_app_seat_active_user_slot
                ON access.acc_app_seat_assignments (account_id, slot_key, user_id)
                WHERE status IN ('active', 'read_only_excess');

            CREATE UNIQUE INDEX IF NOT EXISTS uq_acc_app_seat_active_slot_ordinal
                ON access.acc_app_seat_assignments (account_id, slot_key, seat_ordinal)
                WHERE status IN ('active', 'read_only_excess');

            CREATE INDEX IF NOT EXISTS idx_acc_app_seat_user_lookup
                ON access.acc_app_seat_assignments (account_id, user_id)
                INCLUDE (slot_key, cp_allocation_id, status, seat_ordinal, custody_proof, signing_kid, pool_epoch);

            CREATE INDEX IF NOT EXISTS idx_acc_app_seat_grace_rank
                ON access.acc_app_seat_assignments (account_id, slot_key, is_pinned DESC, seat_ordinal ASC, id ASC)
                WHERE status IN ('active', 'read_only_excess');

            CREATE TABLE IF NOT EXISTS access.acc_seat_mutation_outbox (
                account_id       uuid        NOT NULL,
                id               uuid        NOT NULL DEFAULT pg_catalog.uuidv7(),
                operation_id     uuid        NOT NULL,
                event_type       text        COLLATE "C" NOT NULL
                    CONSTRAINT ck_acc_seat_outbox_event_type
                    CHECK (event_type IN ('seat.custody.confirmed', 'seat.custody.released', 'seat.custody.transferred')),
                cp_allocation_id uuid        NOT NULL,
                slot_key         text        COLLATE "C" NOT NULL
                    CONSTRAINT ck_acc_seat_outbox_slot_key
                    CHECK (slot_key ~ '^(plan:base|app:[a-z][a-z0-9_]{1,47})$'),
                pool_epoch       bigint      NOT NULL CHECK (pool_epoch >= 1),
                payload          jsonb       NOT NULL,
                created_at       timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                dispatched_at    timestamptz NULL,
                PRIMARY KEY (account_id, id),
                CONSTRAINT uq_acc_seat_outbox_operation UNIQUE (account_id, operation_id)
            );

            CREATE INDEX IF NOT EXISTS idx_acc_seat_outbox_pending
                ON access.acc_seat_mutation_outbox (account_id, created_at)
                WHERE dispatched_at IS NULL;
            SQL);

        foreach (['acc_seat_pool_caps', 'acc_app_seat_assignments', 'acc_seat_mutation_outbox'] as $table) {
            $rls->forTable($table)
                ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
                ->withMaintenanceRole('crm_core_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->accountScoped('account_id', 'flexcrm.account_id')
                ->applyToTable();

            $db->statement(sprintf(
                'GRANT SELECT ON TABLE access."%s" TO flexcrm_archiver, flexcrm_replicator',
                $table,
            ));
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS access.acc_seat_mutation_outbox;
            DROP TABLE IF EXISTS access.acc_app_seat_assignments;
            DROP TABLE IF EXISTS access.acc_seat_pool_caps;
            SQL);
    }
};
