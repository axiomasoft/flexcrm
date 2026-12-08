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
        return 'projects';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS projects AUTHORIZATION crm_core_owner;
            REVOKE ALL ON SCHEMA projects FROM PUBLIC;
            GRANT USAGE ON SCHEMA projects
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator, flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA projects
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA projects
                GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            SET LOCAL ROLE crm_core_migrator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA projects
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA projects
                GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            SET LOCAL ROLE crm_core_owner;

            CREATE TABLE IF NOT EXISTS projects.projects (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                code varchar(32) NOT NULL,
                title text NOT NULL,
                kind text NOT NULL CHECK (kind IN ('project', 'workgroup', 'scrum', 'extranet')),
                visibility text NOT NULL DEFAULT 'private' CHECK (visibility IN ('private', 'internal_company', 'public_portal')),
                status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'on_hold', 'completed', 'archived', 'legal_hold')),
                features jsonb NOT NULL DEFAULT '{}'::jsonb,
                scrum_config jsonb NOT NULL DEFAULT '{}'::jsonb,
                custom_fields jsonb COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
                drive_id uuid NOT NULL,
                chat_space_id uuid NOT NULL,
                feed_group_id uuid NOT NULL,
                provisioning_state text NOT NULL DEFAULT 'provisioning' CHECK (provisioning_state IN ('provisioning', 'ready', 'degraded')),
                acl_epoch bigint NOT NULL DEFAULT 1 CHECK (acl_epoch >= 1),
                version integer NOT NULL DEFAULT 1 CHECK (version >= 1),
                owner_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, code)
            );

            CREATE INDEX IF NOT EXISTS idx_projects_company_status
                ON projects.projects (company_id, status, id);

            CREATE TABLE IF NOT EXISTS projects.project_members (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                project_id uuid NOT NULL REFERENCES projects.projects(id) ON DELETE CASCADE,
                company_id uuid NOT NULL,
                user_id uuid NOT NULL,
                project_role text NOT NULL CHECK (project_role IN ('project_owner', 'project_moderator', 'project_member', 'external_guest')),
                guest_scope text NOT NULL DEFAULT 'assigned_or_followed_only' CHECK (guest_scope IN ('project_wide', 'assigned_or_followed_only')),
                required_app_seat text NULL,
                joined_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (project_id, user_id)
            );

            CREATE INDEX IF NOT EXISTS idx_project_members_user
                ON projects.project_members (company_id, user_id, project_id);

            CREATE TABLE IF NOT EXISTS projects.project_department_bindings (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                project_id uuid NOT NULL REFERENCES projects.projects(id) ON DELETE CASCADE,
                company_id uuid NOT NULL,
                dept_path ext.ltree NOT NULL,
                include_subdepartments boolean NOT NULL DEFAULT true,
                default_project_role text NOT NULL DEFAULT 'project_member' CHECK (default_project_role IN ('project_owner', 'project_moderator', 'project_member', 'external_guest')),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (project_id, dept_path)
            );

            CREATE INDEX IF NOT EXISTS idx_project_dept_bindings_path_gist
                ON projects.project_department_bindings USING gist (dept_path ext.gist_ltree_ops);

            CREATE TABLE IF NOT EXISTS projects.project_entity_links (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                project_id uuid NOT NULL REFERENCES projects.projects(id) ON DELETE CASCADE,
                company_id uuid NOT NULL,
                entity_type text COLLATE "C" NOT NULL,
                entity_id uuid NOT NULL,
                expose_summary_to_guests boolean NOT NULL DEFAULT false,
                linked_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (project_id, entity_type, entity_id)
            );

            CREATE INDEX IF NOT EXISTS idx_project_entity_links_entity
                ON projects.project_entity_links (company_id, entity_type, entity_id);

            CREATE TABLE IF NOT EXISTS projects.outbox_events (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                project_id uuid NOT NULL,
                event_type text NOT NULL,
                operation_id uuid NOT NULL,
                idempotency_key text NOT NULL,
                ordering_seq bigint NOT NULL DEFAULT 1 CHECK (ordering_seq >= 1),
                payload_jcs jsonb NOT NULL,
                payload_digest varchar(96) NOT NULL CHECK (payload_digest ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
                state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending', 'leased', 'published', 'uncertain', 'dead_letter')),
                attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0),
                worker_id text NULL,
                lease_token uuid NULL,
                fencing_token bigint NOT NULL DEFAULT 0 CHECK (fencing_token >= 0),
                lease_expires_at timestamptz NULL,
                available_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                published_at timestamptz NULL,
                last_error_code text NULL,
                last_error_detail text NULL,
                traceparent varchar(128) NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, idempotency_key)
            );

            CREATE INDEX IF NOT EXISTS idx_projects_outbox_pending
                ON projects.outbox_events (available_at ASC, ordering_seq ASC, id ASC)
                WHERE state IN ('pending', 'leased');
            SQL);

        $accountBoundExpr = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id');
        $activeCompanyExpr = RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.active_company_id', 'flexcrm.company_id');
        $actorExpr = RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.actor_user_id', 'flexcrm.actor_id');
        $orgScopeLtreeExpr = "(SELECT NULLIF(pg_catalog.btrim(pg_catalog.current_setting('flexcrm.org_scope_ltree', true)), '')::ext.ltree)";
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

        $projectsSelectPredicate = sprintf(
            '(%s IS NOT NULL AND ("company_id" = %s OR "company_id" = ANY(%s::uuid[])) AND ((SELECT current_user) = \'crm_core_worker\' OR "visibility" IN (\'internal_company\', \'public_portal\') OR "owner_user_id" = %s OR EXISTS (SELECT 1 FROM projects.project_members pm WHERE pm.project_id = projects.id AND pm.user_id = %s) OR (%s IS NOT NULL AND EXISTS (SELECT 1 FROM projects.project_department_bindings pdb WHERE pdb.project_id = projects.id AND ((pdb.include_subdepartments AND pdb.dept_path OPERATOR(ext.@>) %s) OR (NOT pdb.include_subdepartments AND pdb.dept_path OPERATOR(ext.=) %s))))))',
            $accountBoundExpr,
            $activeCompanyExpr,
            $visibleCompaniesExpr,
            $actorExpr,
            $actorExpr,
            $orgScopeLtreeExpr,
            $orgScopeLtreeExpr,
            $orgScopeLtreeExpr,
        );

        $companyWritePredicate = sprintf(
            '(%s IS NOT NULL AND "company_id" = %s)',
            $accountBoundExpr,
            $activeCompanyExpr,
        );

        $projectsMutablePredicate = sprintf(
            '(%s IS NOT NULL AND "company_id" = %s AND "status" <> \'legal_hold\')',
            $accountBoundExpr,
            $activeCompanyExpr,
        );

        $rls->forTable('projects')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $projectsSelectPredicate,
                insert: $companyWritePredicate,
                updateUsing: $projectsMutablePredicate,
                updateCheck: $companyWritePredicate,
                delete: $projectsMutablePredicate,
            )
            ->applyToTable();

        $companyReadPredicate = sprintf(
            '(%s IS NOT NULL AND ("company_id" = %s OR "company_id" = ANY(%s::uuid[])))',
            $accountBoundExpr,
            $activeCompanyExpr,
            $visibleCompaniesExpr,
        );

        $rls->forTable('project_members')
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

        $rls->forTable('project_department_bindings')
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

        $rls->forTable('project_entity_links')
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

        $outboxReadPredicate = sprintf(
            '(%s IS NOT NULL AND "account_id" = %s AND ("company_id" = %s OR "company_id" = ANY(%s::uuid[])))',
            $accountBoundExpr,
            $accountBoundExpr,
            $activeCompanyExpr,
            $visibleCompaniesExpr,
        );
        $outboxWritePredicate = sprintf(
            '(%s IS NOT NULL AND "account_id" = %s AND "company_id" = %s)',
            $accountBoundExpr,
            $accountBoundExpr,
            $activeCompanyExpr,
        );

        $rls->forTable('outbox_events')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $outboxReadPredicate,
                insert: $outboxWritePredicate,
                updateUsing: $outboxWritePredicate,
                updateCheck: $outboxWritePredicate,
                delete: $outboxWritePredicate,
            )
            ->applyToTable();
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS projects.outbox_events;
            DROP TABLE IF EXISTS projects.project_entity_links;
            DROP TABLE IF EXISTS projects.project_department_bindings;
            DROP TABLE IF EXISTS projects.project_members;
            DROP TABLE IF EXISTS projects.projects;
            DROP SCHEMA IF EXISTS projects;
            SQL);
    }
};
