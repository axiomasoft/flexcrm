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
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'boards';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS boards AUTHORIZATION crm_core_owner;
            REVOKE ALL ON SCHEMA boards FROM PUBLIC;
            GRANT USAGE ON SCHEMA boards
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator, flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA boards
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA boards
                GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            SET LOCAL ROLE crm_core_migrator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA boards
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA boards
                GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            SET LOCAL ROLE crm_core_owner;

            CREATE TABLE IF NOT EXISTS boards.boards (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                project_id uuid NULL,
                saved_view_id uuid NULL,
                owner_user_id uuid NULL,
                sprint_id uuid NULL,
                title text NOT NULL DEFAULT '',
                column_mode text NOT NULL CHECK (column_mode IN ('stage_backed', 'board_custom', 'personal_plan')),
                entity_type text COLLATE "C" NOT NULL,
                sub_group_by_field text NULL,
                version integer NOT NULL DEFAULT 1 CHECK (version >= 1),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CONSTRAINT chk_boards_personal_plan_owner CHECK ((column_mode = 'personal_plan') = (owner_user_id IS NOT NULL AND project_id IS NULL))
            );

            CREATE INDEX IF NOT EXISTS idx_boards_company_entity
                ON boards.boards (company_id, entity_type, column_mode);

            CREATE TABLE IF NOT EXISTS boards.board_columns (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                board_id uuid NOT NULL REFERENCES boards.boards(id) ON DELETE CASCADE,
                company_id uuid NOT NULL,
                linked_stage_id uuid NULL,
                title text NOT NULL,
                rank_key text COLLATE "C" NOT NULL CHECK (rank_key ~ '^[0-9A-Za-z]{1,128}$'),
                wip_limit_soft integer NULL CHECK (wip_limit_soft IS NULL OR wip_limit_soft > 0),
                wip_limit_hard integer NULL CHECK (wip_limit_hard IS NULL OR wip_limit_hard > 0),
                is_default_unplanned boolean NOT NULL DEFAULT false,
                is_terminal_done boolean NOT NULL DEFAULT false,
                auto_mutations jsonb NOT NULL DEFAULT '[]'::jsonb,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );

            CREATE INDEX IF NOT EXISTS idx_board_columns_order
                ON boards.board_columns (board_id, rank_key COLLATE "C" ASC, id ASC);

            CREATE TABLE IF NOT EXISTS boards.board_card_positions (
                board_id uuid NOT NULL REFERENCES boards.boards(id) ON DELETE CASCADE,
                entity_type text COLLATE "C" NOT NULL,
                entity_id uuid NOT NULL,
                company_id uuid NOT NULL,
                column_id uuid NOT NULL REFERENCES boards.board_columns(id) ON DELETE CASCADE,
                sprint_id uuid NULL,
                rank_key text COLLATE "C" NOT NULL CHECK (rank_key ~ '^[0-9A-Za-z]{1,128}$'),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (board_id, entity_type, entity_id)
            ) WITH (autovacuum_parallel_workers = 2);

            CREATE INDEX IF NOT EXISTS idx_board_card_positions_rank
                ON boards.board_card_positions (board_id, column_id, rank_key COLLATE "C" ASC, entity_id ASC);

            CREATE TABLE IF NOT EXISTS boards.entity_dependencies (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                predecessor_type text COLLATE "C" NOT NULL,
                predecessor_id uuid NOT NULL,
                successor_type text COLLATE "C" NOT NULL,
                successor_id uuid NOT NULL,
                dep_type text NOT NULL CHECK (dep_type IN ('FS', 'SS', 'FF', 'SF')),
                lag_work_minutes integer NOT NULL DEFAULT 0,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CONSTRAINT chk_entity_deps_no_self_loop CHECK (NOT (predecessor_type = successor_type AND predecessor_id = successor_id)),
                UNIQUE (company_id, predecessor_type, predecessor_id, successor_type, successor_id, dep_type)
            );

            CREATE INDEX IF NOT EXISTS idx_entity_deps_predecessor
                ON boards.entity_dependencies (company_id, predecessor_type, predecessor_id);

            CREATE INDEX IF NOT EXISTS idx_entity_deps_successor
                ON boards.entity_dependencies (company_id, successor_type, successor_id);
            SQL);

        $accountBoundExpr = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id');
        $activeCompanyExpr = RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.active_company_id', 'flexcrm.company_id');
        $actorExpr = RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.actor_user_id', 'flexcrm.actor_id');
        $visibleCompaniesExpr = <<<'SQL'
            (SELECT COALESCE(
                CASE
                    WHEN pg_catalog.left(pg_catalog.btrim(pg_catalog.current_setting('flexcrm.visible_company_ids', true)), 1) = '{'
                        THEN NULLIF(pg_catalog.btrim(pg_catalog.current_setting('flexcrm.visible_company_ids', true)), '')::uuid[]
                    ELSE pg_catalog.string_to_array(NULLIF(pg_catalog.btrim(pg_catalog.current_setting('flexcrm.visible_company_ids', true)), ''), ',')::uuid[]
                END,
                ARRAY[]::uuid[]
            ))
            SQL;

        $boardsSelectPredicate = sprintf(
            '(%s IS NOT NULL AND ("company_id" = %s OR "company_id" = ANY(%s::uuid[])) AND ("column_mode" <> \'personal_plan\' OR "owner_user_id" = %s))',
            $accountBoundExpr,
            $activeCompanyExpr,
            $visibleCompaniesExpr,
            $actorExpr,
        );

        $boardsWritePredicate = sprintf(
            '(%s IS NOT NULL AND "company_id" = %s AND ("column_mode" <> \'personal_plan\' OR "owner_user_id" = %s))',
            $accountBoundExpr,
            $activeCompanyExpr,
            $actorExpr,
        );

        $rls->forTable('boards')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $boardsSelectPredicate,
                insert: $boardsWritePredicate,
                updateUsing: $boardsWritePredicate,
                updateCheck: $boardsWritePredicate,
                delete: $boardsWritePredicate,
            )
            ->applyToTable();

        $companyReadPredicate = sprintf(
            '(%s IS NOT NULL AND ("company_id" = %s OR "company_id" = ANY(%s::uuid[])))',
            $accountBoundExpr,
            $activeCompanyExpr,
            $visibleCompaniesExpr,
        );
        $companyWritePredicate = sprintf(
            '(%s IS NOT NULL AND "company_id" = %s)',
            $accountBoundExpr,
            $activeCompanyExpr,
        );

        $rls->forTable('board_columns')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $companyReadPredicate,
                insert: $companyWritePredicate,
                updateUsing: $companyWritePredicate,
                updateCheck: $companyWritePredicate,
                delete: $companyWritePredicate,
            )
            ->applyToTable();

        $rls->forTable('board_card_positions')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $companyReadPredicate,
                insert: $companyWritePredicate,
                updateUsing: $companyWritePredicate,
                updateCheck: $companyWritePredicate,
                delete: $companyWritePredicate,
            )
            ->applyToTable();

        $rls->forTable('entity_dependencies')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $companyReadPredicate,
                insert: $companyWritePredicate,
                updateUsing: $companyWritePredicate,
                updateCheck: $companyWritePredicate,
                delete: $companyWritePredicate,
            )
            ->applyToTable();
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS boards.entity_dependencies;
            DROP TABLE IF EXISTS boards.board_card_positions;
            DROP TABLE IF EXISTS boards.board_columns;
            DROP TABLE IF EXISTS boards.boards;
            DROP SCHEMA IF EXISTS boards;
            SQL);
    }
};
