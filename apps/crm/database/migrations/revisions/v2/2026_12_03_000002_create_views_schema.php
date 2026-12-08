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
        return 'views';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS views AUTHORIZATION crm_core_owner;
            REVOKE ALL ON SCHEMA views FROM PUBLIC;
            GRANT USAGE ON SCHEMA views
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator, flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA views
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA views
                GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            SET LOCAL ROLE crm_core_migrator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA views
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA views
                GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            SET LOCAL ROLE crm_core_owner;

            CREATE TABLE IF NOT EXISTS views.saved_views (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                entity_type text COLLATE "C" NOT NULL CHECK (entity_type ~ '^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$'),
                owner_user_id uuid NOT NULL,
                title text NOT NULL DEFAULT '',
                view_type text COLLATE "C" NOT NULL CHECK (view_type IN ('board', 'list', 'gantt', 'calendar', 'scrum_backlog')),
                visibility text COLLATE "C" NOT NULL CHECK (visibility IN ('private', 'shared')),
                creator_timezone text NOT NULL DEFAULT 'UTC',
                filter_ast jsonb NOT NULL DEFAULT '{}'::jsonb,
                sort_spec jsonb NOT NULL DEFAULT '[]'::jsonb,
                display_fields jsonb NOT NULL DEFAULT '[]'::jsonb,
                version integer NOT NULL DEFAULT 1 CHECK (version >= 1),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE INDEX IF NOT EXISTS idx_views_saved_views_lookup
                ON views.saved_views (company_id, entity_type, owner_user_id, id);

            CREATE TABLE IF NOT EXISTS views.saved_view_shares (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                saved_view_id uuid NOT NULL REFERENCES views.saved_views(id) ON DELETE CASCADE,
                company_id uuid NOT NULL,
                target_kind text COLLATE "C" NOT NULL CHECK (target_kind IN ('role', 'department', 'user', 'company')),
                target_ref text NOT NULL CHECK (
                    pg_catalog.length(target_ref) BETWEEN 1 AND 256
                    AND (target_kind <> 'department' OR target_ref ~ '^[A-Za-z0-9_]+(\.[A-Za-z0-9_]+)*$')
                ),
                can_edit boolean NOT NULL DEFAULT false,
                UNIQUE (saved_view_id, target_kind, target_ref)
            );

            CREATE INDEX IF NOT EXISTS idx_views_saved_view_shares_target
                ON views.saved_view_shares (company_id, target_kind, target_ref, saved_view_id);

            CREATE TABLE IF NOT EXISTS views.saved_view_pins (
                user_id uuid NOT NULL,
                saved_view_id uuid NOT NULL REFERENCES views.saved_views(id) ON DELETE CASCADE,
                company_id uuid NOT NULL,
                sort_order integer NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, saved_view_id)
            );

            CREATE INDEX IF NOT EXISTS idx_views_saved_view_pins_order
                ON views.saved_view_pins (company_id, user_id, sort_order, saved_view_id);

            CREATE OR REPLACE FUNCTION views.is_saved_view_owner(
                p_saved_view_id uuid,
                p_company_id uuid,
                p_actor_user_id uuid
            ) RETURNS boolean
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog
            AS $$
                SELECT EXISTS (
                    SELECT 1
                      FROM views.saved_views v
                     WHERE v.id = p_saved_view_id
                       AND v.company_id = p_company_id
                       AND v.owner_user_id = p_actor_user_id
                );
            $$;

            ALTER FUNCTION views.is_saved_view_owner(uuid, uuid, uuid) OWNER TO crm_core_owner;
            REVOKE ALL ON FUNCTION views.is_saved_view_owner(uuid, uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION views.is_saved_view_owner(uuid, uuid, uuid) TO crm_core_runtime, crm_core_worker;
            SQL);

        $accountBoundExpr = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id');
        $activeCompanyExpr = RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.active_company_id', 'flexcrm.company_id');
        $actorExpr = RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.actor_user_id', 'flexcrm.actor_id');
        $activeRoleExpr = RlsPolicyBuilder::gucTextExpr('flexcrm.active_role_id');
        $orgScopeLtreeExpr = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.org_scope_ltree', true), '')::ext.ltree)";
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

        $shareMatchExpr = static fn (string $requireEditSql): string => sprintf(
            'EXISTS (
                SELECT 1
                  FROM views.saved_view_shares s
                 WHERE s.saved_view_id = views.saved_views.id
                   AND s.company_id = views.saved_views.company_id
                   %s
                   AND (
                       (s.target_kind = \'user\' AND s.target_ref = %s::text)
                       OR (s.target_kind = \'role\' AND %s IS NOT NULL AND s.target_ref = %s)
                       OR (s.target_kind = \'company\' AND s.target_ref = views.saved_views.company_id::text)
                       OR (CASE
                           WHEN s.target_kind = \'department\' AND %s IS NOT NULL
                               THEN s.target_ref::ext.ltree OPERATOR(ext.@>) %s
                           ELSE false
                       END)
                   )
            )',
            $requireEditSql,
            $actorExpr,
            $activeRoleExpr,
            $activeRoleExpr,
            $orgScopeLtreeExpr,
            $orgScopeLtreeExpr,
        );

        $savedViewsSelect = sprintf(
            '(%s IS NOT NULL AND ("company_id" = %s OR "company_id" = ANY(%s::uuid[])) AND ("owner_user_id" = %s OR ("visibility" = \'shared\' AND %s)))',
            $accountBoundExpr,
            $activeCompanyExpr,
            $visibleCompaniesExpr,
            $actorExpr,
            $shareMatchExpr(''),
        );

        $savedViewsInsert = sprintf(
            '(%s IS NOT NULL AND "company_id" = %s AND "owner_user_id" = %s)',
            $accountBoundExpr,
            $activeCompanyExpr,
            $actorExpr,
        );

        $savedViewsUpdateUsing = sprintf(
            '(%s IS NOT NULL AND "company_id" = %s AND ("owner_user_id" = %s OR ("visibility" = \'shared\' AND %s)))',
            $accountBoundExpr,
            $activeCompanyExpr,
            $actorExpr,
            $shareMatchExpr('AND s.can_edit = true'),
        );

        $savedViewsUpdateCheck = sprintf(
            '(%s IS NOT NULL AND "company_id" = %s AND (("owner_user_id" = %s AND (SELECT views.is_saved_view_owner("id", "company_id", %s))) OR ("visibility" = \'shared\' AND (SELECT views.is_saved_view_owner("id", "company_id", "owner_user_id")) AND %s)))',
            $accountBoundExpr,
            $activeCompanyExpr,
            $actorExpr,
            $actorExpr,
            $shareMatchExpr('AND s.can_edit = true'),
        );

        $savedViewsDelete = sprintf(
            '(%s IS NOT NULL AND "company_id" = %s AND "owner_user_id" = %s)',
            $accountBoundExpr,
            $activeCompanyExpr,
            $actorExpr,
        );

        $rls->forTable('saved_views')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $savedViewsSelect,
                insert: $savedViewsInsert,
                updateUsing: $savedViewsUpdateUsing,
                updateCheck: $savedViewsUpdateCheck,
                delete: $savedViewsDelete,
            )
            ->applyToTable();

        // Allow crm_core_owner (subject to FORCE RLS) to read saved_views inside views.is_saved_view_owner()
        // without querying saved_view_shares, preventing 42P17 RLS recursion while keeping fail-closed scope isolation.
        $db->statement(sprintf(
            'CREATE POLICY "saved_views_owner_select" ON "views"."saved_views" AS PERMISSIVE FOR SELECT TO "crm_core_owner" USING ((%s IS NOT NULL AND "company_id" = %s));',
            $accountBoundExpr,
            $activeCompanyExpr,
        ));

        // saved_view_shares SELECT and write policies never trigger saved_views RLS recursion (42P17)
        $sharesSelect = sprintf(
            '(%s IS NOT NULL AND ("company_id" = %s OR "company_id" = ANY(%s::uuid[])))',
            $accountBoundExpr,
            $activeCompanyExpr,
            $visibleCompaniesExpr,
        );

        $sharesWrite = sprintf(
            '(%s IS NOT NULL AND "company_id" = %s AND (SELECT views.is_saved_view_owner("saved_view_id", "company_id", %s)))',
            $accountBoundExpr,
            $activeCompanyExpr,
            $actorExpr,
        );

        $rls->forTable('saved_view_shares')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $sharesSelect,
                insert: $sharesWrite,
                updateUsing: $sharesWrite,
                updateCheck: $sharesWrite,
                delete: $sharesWrite,
            )
            ->applyToTable();

        $pinsSelect = sprintf(
            '(%s IS NOT NULL AND ("company_id" = %s OR "company_id" = ANY(%s::uuid[])) AND "user_id" = %s)',
            $accountBoundExpr,
            $activeCompanyExpr,
            $visibleCompaniesExpr,
            $actorExpr,
        );

        $pinsWrite = sprintf(
            '(%s IS NOT NULL AND "company_id" = %s AND "user_id" = %s)',
            $accountBoundExpr,
            $activeCompanyExpr,
            $actorExpr,
        );

        $rls->forTable('saved_view_pins')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $pinsSelect,
                insert: $pinsWrite,
                updateUsing: $pinsWrite,
                updateCheck: $pinsWrite,
                delete: $pinsWrite,
            )
            ->applyToTable();

        // Idempotently migrate any legacy saved views from tasks.saved_views / tasks.sys_saved_views without cross-schema FKs
        $db->unprepared(<<<'SQL'
            DO $$
            DECLARE
                v_source text;
            BEGIN
                IF pg_catalog.to_regclass('tasks.saved_views') IS NOT NULL THEN
                    v_source := 'tasks.saved_views';
                ELSIF pg_catalog.to_regclass('tasks.sys_saved_views') IS NOT NULL THEN
                    v_source := 'tasks.sys_saved_views';
                ELSE
                    v_source := NULL;
                END IF;

                IF v_source IS NOT NULL THEN
                    EXECUTE pg_catalog.format($q$
                        INSERT INTO views.saved_views (
                            id, company_id, entity_type, owner_user_id, title,
                            view_type, visibility, creator_timezone,
                            filter_ast, sort_spec, display_fields, version, created_at, updated_at
                        )
                        SELECT
                            src.id,
                            src.workspace_id::uuid,
                            CASE
                                WHEN src.entity_code ~ '^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$' THEN src.entity_code
                                ELSE 'tasks.task'
                            END,
                            COALESCE(NULLIF(src.owner_id, '')::uuid, src.created_by::uuid),
                            COALESCE(src.name->>'en', src.name->>'ru', 'Saved View'),
                            CASE
                                WHEN src.kind IN ('board', 'list', 'gantt', 'calendar', 'scrum_backlog') THEN src.kind
                                ELSE 'list'
                            END,
                            CASE WHEN src.owner_id IS NULL THEN 'shared' ELSE 'private' END,
                            'UTC',
                            COALESCE(src.config->'filters', '{}'::jsonb),
                            COALESCE(src.config->'sorts', '[]'::jsonb),
                            COALESCE(src.config->'columns', '[]'::jsonb),
                            GREATEST(1, src.revision::integer),
                            COALESCE(src.created_at, now()),
                            COALESCE(src.updated_at, now())
                        FROM %s src
                        WHERE src.workspace_id ~ '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$'
                          AND COALESCE(NULLIF(src.owner_id, ''), src.created_by) ~ '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$'
                        ON CONFLICT (id) DO NOTHING
                    $q$, v_source);
                END IF;
            END $$;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS views.saved_view_pins;
            DROP TABLE IF EXISTS views.saved_view_shares;
            DROP TABLE IF EXISTS views.saved_views;
            DROP FUNCTION IF EXISTS views.is_saved_view_owner(uuid, uuid, uuid);
            DROP SCHEMA IF EXISTS views;
            SQL);
    }
};
