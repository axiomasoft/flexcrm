<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E6.2 — Full PG 19 `access.*` schema for custom roles, ltree/resource assignments, SingleActiveRole sessions,
 * entity shares, 4-dimensional epoch tracking, SECURITY DEFINER `access.verify_epoch_fence_v1` (S07),
 * and serialized Anti-Lockout DB trigger `access.enforce_last_account_owner()` (S09).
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
        $db->unprepared('SET LOCAL search_path = pg_catalog, access, ext, pg_temp');

        $this->ensureCoreRoleAndSessionTables($db, $rls);
        $this->createAssignmentsSharesAndEpochTables($db, $rls);
        $this->updateScopeRankHelper($db);
        $this->installEpochFenceFunctions($db);
        $this->installAntiLockoutTriggers($db);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_acc_role_assignments_enforce_last_owner ON access.acc_role_assignments;
            DO $$
            BEGIN
                IF pg_catalog.to_regclass('access.role_permissions') IS NOT NULL THEN
                    EXECUTE 'DROP TRIGGER IF EXISTS trg_acc_role_permissions_enforce_last_owner ON access.role_permissions';
                END IF;
                IF EXISTS (
                    SELECT 1 FROM pg_catalog.pg_class c
                    JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                    WHERE n.nspname = 'access' AND c.relname = 'acc_role_permissions' AND c.relkind = 'r'
                ) THEN
                    EXECUTE 'DROP TRIGGER IF EXISTS trg_acc_role_permissions_enforce_last_owner ON access.acc_role_permissions';
                END IF;
                IF pg_catalog.to_regclass('org.memberships') IS NOT NULL THEN
                    EXECUTE 'DROP TRIGGER IF EXISTS trg_org_memberships_enforce_last_owner ON org.memberships';
                END IF;
            END $$;

            DROP FUNCTION IF EXISTS access.enforce_last_account_owner();
            DROP FUNCTION IF EXISTS access.enforce_last_account_owner_membership();
            DROP FUNCTION IF EXISTS access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint);
            DROP FUNCTION IF EXISTS access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint);

            DROP TABLE IF EXISTS access.acc_subject_epochs;
            DROP TABLE IF EXISTS access.acc_account_epochs;
            DROP TABLE IF EXISTS access.acc_entity_shares;
            DROP TABLE IF EXISTS access.acc_role_assignments;
            SQL);
    }

    private function ensureCoreRoleAndSessionTables(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $rolesState = $this->relationKind($db, 'access', 'roles');
        $accRolesState = $this->relationKind($db, 'access', 'acc_roles');

        if ($rolesState === 'r') {
            $db->unprepared(<<<'SQL'
                ALTER TABLE access.roles
                    ADD COLUMN IF NOT EXISTS account_id uuid,
                    ADD COLUMN IF NOT EXISTS slug text,
                    ADD COLUMN IF NOT EXISTS archetype text,
                    ADD COLUMN IF NOT EXISTS required_app_slot text,
                    ADD COLUMN IF NOT EXISTS version bigint NOT NULL DEFAULT 1;

                ALTER TABLE access.roles
                    ALTER COLUMN scope_ceiling SET DEFAULT 'holding_all';

                UPDATE access.roles
                   SET slug = code
                 WHERE slug IS NULL;

                CREATE UNIQUE INDEX IF NOT EXISTS uq_acc_roles_account_id
                    ON access.roles (account_id, id);

                CREATE UNIQUE INDEX IF NOT EXISTS uq_acc_roles_account_slug
                    ON access.roles (account_id, slug);

                CREATE OR REPLACE FUNCTION access.trg_roles_sync_canonical_columns()
                RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog, access, pg_temp
                AS $$
                BEGIN
                    IF NEW.slug IS NULL AND NEW.code IS NOT NULL THEN
                        NEW.slug := NEW.code;
                    ELSIF NEW.code IS NULL AND NEW.slug IS NOT NULL THEN
                        NEW.code := pg_catalog.left(pg_catalog.regexp_replace(NEW.slug, '[^a-z0-9_]', '_', 'g'), 64);
                    END IF;
                    IF NEW.scope_ceiling IS NULL THEN
                        NEW.scope_ceiling := 'holding_all';
                    END IF;
                    IF NEW.version IS NULL OR NEW.version < 1 THEN
                        NEW.version := COALESCE(NEW.role_revision, 1);
                    END IF;
                    RETURN NEW;
                END;
                $$;

                DROP TRIGGER IF EXISTS trg_roles_sync_canonical_columns ON access.roles;
                CREATE TRIGGER trg_roles_sync_canonical_columns
                    BEFORE INSERT OR UPDATE ON access.roles
                    FOR EACH ROW EXECUTE FUNCTION access.trg_roles_sync_canonical_columns();

                DROP POLICY IF EXISTS p_acc_roles_select ON access.roles;
                DROP POLICY IF EXISTS p_acc_roles_insert ON access.roles;
                DROP POLICY IF EXISTS p_acc_roles_update ON access.roles;
                DROP POLICY IF EXISTS p_acc_roles_delete ON access.roles;
                DROP POLICY IF EXISTS p_acc_roles_system ON access.roles;
                DROP POLICY IF EXISTS roles_select ON access.roles;
                DROP POLICY IF EXISTS roles_insert ON access.roles;
                DROP POLICY IF EXISTS roles_update ON access.roles;
                DROP POLICY IF EXISTS roles_delete ON access.roles;
                DROP POLICY IF EXISTS roles_maint ON access.roles;
                SQL);
            $this->applyAccountRls($db, $rls, 'roles');
            $db->unprepared(<<<'SQL'
                CREATE OR REPLACE VIEW access.acc_roles
                    WITH (security_invoker = true) AS
                    SELECT * FROM access.roles;
                ALTER VIEW access.acc_roles OWNER TO crm_core_owner;
                REVOKE ALL ON TABLE access.acc_roles FROM PUBLIC;
                GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE access.acc_roles
                    TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
                GRANT SELECT ON TABLE access.acc_roles TO flexcrm_archiver, flexcrm_replicator;
                SQL);
        } elseif ($accRolesState === null) {
            $db->unprepared(<<<'SQL'
                CREATE TABLE access.acc_roles (
                    account_id        uuid        NOT NULL,
                    id                uuid        NOT NULL DEFAULT pg_catalog.uuidv7(),
                    slug              text        NOT NULL CHECK (slug ~ '^[a-z][a-z0-9_.-]{1,63}$'),
                    name              text        NOT NULL,
                    archetype         text        NULL CHECK (archetype IS NULL OR archetype IN (
                        'system_account_owner', 'system_company_admin', 'system_department_head', 'system_employee', 'system_external_collaborator'
                    )),
                    required_app_slot text        NULL CHECK (required_app_slot IS NULL OR required_app_slot ~ '^(plan|app|addon|pack):[a-z][a-z0-9_]{1,47}$'),
                    is_system         boolean     NOT NULL DEFAULT false,
                    is_archived       boolean     NOT NULL DEFAULT false,
                    version           bigint      NOT NULL DEFAULT 1 CHECK (version >= 1),
                    created_at        timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                    updated_at        timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                    PRIMARY KEY (account_id, id),
                    CONSTRAINT uq_acc_roles_account_slug UNIQUE (account_id, slug)
                );
                SQL);
            $this->applyAccountRls($db, $rls, 'acc_roles');
        } elseif ($accRolesState === 'r') {
            $db->unprepared(<<<'SQL'
                ALTER TABLE access.acc_roles
                    ADD COLUMN IF NOT EXISTS account_id uuid,
                    ADD COLUMN IF NOT EXISTS slug text,
                    ADD COLUMN IF NOT EXISTS archetype text,
                    ADD COLUMN IF NOT EXISTS required_app_slot text,
                    ADD COLUMN IF NOT EXISTS version bigint NOT NULL DEFAULT 1;
                SQL);
        }

        $permsState = $this->relationKind($db, 'access', 'role_permissions');
        $accPermsState = $this->relationKind($db, 'access', 'acc_role_permissions');

        if ($permsState === 'r') {
            $db->unprepared(<<<'SQL'
                ALTER TABLE access.role_permissions
                    ADD COLUMN IF NOT EXISTS account_id uuid,
                    ADD COLUMN IF NOT EXISTS fls_overrides jsonb NOT NULL DEFAULT '{}'::jsonb,
                    ADD COLUMN IF NOT EXISTS allowed_stage_ids uuid[] NULL,
                    ADD COLUMN IF NOT EXISTS abac_caveat jsonb NULL;

                ALTER TABLE access.role_permissions
                    ALTER COLUMN module_key SET DEFAULT 'access',
                    ALTER COLUMN entity_key SET DEFAULT 'resource',
                    ALTER COLUMN action SET DEFAULT 'access';

                CREATE UNIQUE INDEX IF NOT EXISTS uq_acc_role_permissions_account_role_key
                    ON access.role_permissions (account_id, role_id, permission_key);

                CREATE OR REPLACE FUNCTION access.trg_role_permissions_sync_canonical_columns()
                RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog, access, pg_temp
                AS $$
                DECLARE
                    v_parts text[];
                BEGIN
                    IF NEW.permission_key IS NOT NULL THEN
                        v_parts := pg_catalog.string_to_array(NEW.permission_key, '.');
                        IF NEW.module_key IS NULL OR NEW.module_key = '' THEN
                            NEW.module_key := COALESCE(v_parts[1], 'access');
                        END IF;
                        IF NEW.entity_key IS NULL OR NEW.entity_key = '' THEN
                            NEW.entity_key := COALESCE(v_parts[2], 'resource');
                        END IF;
                        IF NEW.action IS NULL OR NEW.action = '' THEN
                            NEW.action := COALESCE(v_parts[3], v_parts[2], 'access');
                        END IF;
                    END IF;
                    IF NEW.fls_overrides IS NULL THEN
                        NEW.fls_overrides := COALESCE(NEW.field_policy_json, '{}'::jsonb);
                    END IF;
                    IF NEW.field_policy_json IS NULL THEN
                        NEW.field_policy_json := COALESCE(NEW.fls_overrides, '{}'::jsonb);
                    END IF;
                    RETURN NEW;
                END;
                $$;

                DROP TRIGGER IF EXISTS trg_role_permissions_sync_canonical_columns ON access.role_permissions;
                CREATE TRIGGER trg_role_permissions_sync_canonical_columns
                    BEFORE INSERT OR UPDATE ON access.role_permissions
                    FOR EACH ROW EXECUTE FUNCTION access.trg_role_permissions_sync_canonical_columns();

                DROP POLICY IF EXISTS p_acc_role_permissions_select ON access.role_permissions;
                DROP POLICY IF EXISTS p_acc_role_permissions_insert ON access.role_permissions;
                DROP POLICY IF EXISTS p_acc_role_permissions_update ON access.role_permissions;
                DROP POLICY IF EXISTS p_acc_role_permissions_delete ON access.role_permissions;
                DROP POLICY IF EXISTS p_acc_role_permissions_system ON access.role_permissions;
                DROP POLICY IF EXISTS role_permissions_select ON access.role_permissions;
                DROP POLICY IF EXISTS role_permissions_insert ON access.role_permissions;
                DROP POLICY IF EXISTS role_permissions_update ON access.role_permissions;
                DROP POLICY IF EXISTS role_permissions_delete ON access.role_permissions;
                DROP POLICY IF EXISTS role_permissions_maint ON access.role_permissions;
                SQL);
            $this->applyAccountRls($db, $rls, 'role_permissions');
            $db->unprepared(<<<'SQL'
                CREATE OR REPLACE VIEW access.acc_role_permissions
                    WITH (security_invoker = true) AS
                    SELECT * FROM access.role_permissions;
                ALTER VIEW access.acc_role_permissions OWNER TO crm_core_owner;
                REVOKE ALL ON TABLE access.acc_role_permissions FROM PUBLIC;
                GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE access.acc_role_permissions
                    TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
                GRANT SELECT ON TABLE access.acc_role_permissions TO flexcrm_archiver, flexcrm_replicator;
                SQL);
        } elseif ($accPermsState === null) {
            $db->unprepared(<<<'SQL'
                CREATE TABLE access.acc_role_permissions (
                    account_id        uuid   NOT NULL,
                    role_id           uuid   NOT NULL,
                    permission_key    text   NOT NULL CHECK (
                        permission_key ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$'
                        AND permission_key !~ '^ai\.'
                    ),
                    data_scope        text   NOT NULL CHECK (data_scope IN (
                        'none', 'own', 'assigned_object', 'coassignee', 'department', 'department_tree',
                        'company', 'holding_subtree', 'holding_all'
                    )),
                    fls_overrides     jsonb  NOT NULL DEFAULT '{}'::jsonb,
                    allowed_stage_ids uuid[] NULL,
                    abac_caveat       jsonb  NULL,
                    PRIMARY KEY (account_id, role_id, permission_key)
                );
                SQL);
            $this->applyAccountRls($db, $rls, 'acc_role_permissions');
        } elseif ($accPermsState === 'r') {
            $db->unprepared(<<<'SQL'
                ALTER TABLE access.acc_role_permissions
                    ADD COLUMN IF NOT EXISTS account_id uuid,
                    ADD COLUMN IF NOT EXISTS fls_overrides jsonb NOT NULL DEFAULT '{}'::jsonb,
                    ADD COLUMN IF NOT EXISTS allowed_stage_ids uuid[] NULL,
                    ADD COLUMN IF NOT EXISTS abac_caveat jsonb NULL;
                SQL);
        }

        $sessionsState = $this->relationKind($db, 'access', 'active_role_sessions');
        $accSessionsState = $this->relationKind($db, 'access', 'acc_active_role_sessions');

        if ($sessionsState === 'r') {
            $db->unprepared(<<<'SQL'
                ALTER TABLE access.active_role_sessions
                    ADD COLUMN IF NOT EXISTS account_id uuid,
                    ADD COLUMN IF NOT EXISTS session_id uuid,
                    ADD COLUMN IF NOT EXISTS user_id uuid,
                    ADD COLUMN IF NOT EXISTS fallback_role_id uuid NULL,
                    ADD COLUMN IF NOT EXISTS active_assignment_id uuid NULL,
                    ADD COLUMN IF NOT EXISTS bound_company_id uuid NULL,
                    ADD COLUMN IF NOT EXISTS role_epoch bigint NOT NULL DEFAULT 1,
                    ADD COLUMN IF NOT EXISTS updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp();

                ALTER TABLE access.active_role_sessions
                    ALTER COLUMN session_key DROP NOT NULL,
                    ALTER COLUMN channel DROP NOT NULL,
                    ALTER COLUMN principal_type DROP NOT NULL,
                    ALTER COLUMN principal_id DROP NOT NULL,
                    ALTER COLUMN company_id DROP NOT NULL,
                    ALTER COLUMN active_role_id DROP NOT NULL,
                    ALTER COLUMN assignment_id DROP NOT NULL;

                CREATE UNIQUE INDEX IF NOT EXISTS uq_acc_active_role_sessions_account_session
                    ON access.active_role_sessions (account_id, session_id);

                CREATE INDEX IF NOT EXISTS idx_acc_active_role_sessions_account_user
                    ON access.active_role_sessions (account_id, user_id)
                    WHERE account_id IS NOT NULL AND user_id IS NOT NULL;

                CREATE OR REPLACE FUNCTION access.trg_active_role_sessions_sync_canonical_columns()
                RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog, access, pg_temp
                AS $$
                BEGIN
                    IF NEW.company_id IS NULL AND NEW.bound_company_id IS NOT NULL THEN
                        NEW.company_id := NEW.bound_company_id;
                    ELSIF NEW.bound_company_id IS NULL AND NEW.company_id IS NOT NULL THEN
                        NEW.bound_company_id := NEW.company_id;
                    END IF;
                    IF NEW.user_id IS NULL AND NEW.principal_id IS NOT NULL THEN
                        NEW.user_id := NEW.principal_id;
                    ELSIF NEW.principal_id IS NULL AND NEW.user_id IS NOT NULL THEN
                        NEW.principal_id := NEW.user_id;
                    END IF;
                    IF NEW.principal_type IS NULL AND NEW.user_id IS NOT NULL THEN
                        NEW.principal_type := 'user';
                    END IF;
                    IF NEW.channel IS NULL THEN
                        NEW.channel := 'web_session';
                    END IF;
                    IF NEW.session_key IS NULL AND NEW.session_id IS NOT NULL THEN
                        NEW.session_key := NEW.session_id::text;
                    END IF;
                    IF NEW.updated_at IS NULL THEN
                        NEW.updated_at := pg_catalog.clock_timestamp();
                    END IF;
                    RETURN NEW;
                END;
                $$;

                DROP TRIGGER IF EXISTS trg_active_role_sessions_sync_canonical_columns ON access.active_role_sessions;
                CREATE TRIGGER trg_active_role_sessions_sync_canonical_columns
                    BEFORE INSERT OR UPDATE ON access.active_role_sessions
                    FOR EACH ROW EXECUTE FUNCTION access.trg_active_role_sessions_sync_canonical_columns();

                DROP POLICY IF EXISTS p_acc_active_role_sessions_select ON access.active_role_sessions;
                DROP POLICY IF EXISTS p_acc_active_role_sessions_insert ON access.active_role_sessions;
                DROP POLICY IF EXISTS p_acc_active_role_sessions_update ON access.active_role_sessions;
                DROP POLICY IF EXISTS p_acc_active_role_sessions_delete ON access.active_role_sessions;
                DROP POLICY IF EXISTS p_acc_active_role_sessions_system ON access.active_role_sessions;
                DROP POLICY IF EXISTS active_role_sessions_select ON access.active_role_sessions;
                DROP POLICY IF EXISTS active_role_sessions_insert ON access.active_role_sessions;
                DROP POLICY IF EXISTS active_role_sessions_update ON access.active_role_sessions;
                DROP POLICY IF EXISTS active_role_sessions_delete ON access.active_role_sessions;
                DROP POLICY IF EXISTS active_role_sessions_maint ON access.active_role_sessions;
                SQL);
            $this->applyAccountRls($db, $rls, 'active_role_sessions');
            $db->unprepared(<<<'SQL'
                CREATE OR REPLACE VIEW access.acc_active_role_sessions
                    WITH (security_invoker = true) AS
                    SELECT * FROM access.active_role_sessions;
                ALTER VIEW access.acc_active_role_sessions OWNER TO crm_core_owner;
                REVOKE ALL ON TABLE access.acc_active_role_sessions FROM PUBLIC;
                GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE access.acc_active_role_sessions
                    TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
                GRANT SELECT ON TABLE access.acc_active_role_sessions TO flexcrm_archiver, flexcrm_replicator;
                SQL);
        } elseif ($accSessionsState === null) {
            $db->unprepared(<<<'SQL'
                CREATE TABLE access.acc_active_role_sessions (
                    account_id           uuid        NOT NULL,
                    session_id           uuid        NOT NULL,
                    user_id              uuid        NOT NULL,
                    active_role_id       uuid        NULL,
                    fallback_role_id     uuid        NULL,
                    active_assignment_id uuid        NULL,
                    bound_company_id     uuid        NULL,
                    role_epoch           bigint      NOT NULL DEFAULT 1 CHECK (role_epoch >= 1),
                    updated_at           timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                    PRIMARY KEY (account_id, session_id)
                );
                CREATE INDEX idx_acc_active_role_sessions_user
                    ON access.acc_active_role_sessions (account_id, user_id, bound_company_id);
                SQL);
            $this->applyAccountRls($db, $rls, 'acc_active_role_sessions');
        } elseif ($accSessionsState === 'r') {
            $db->unprepared(<<<'SQL'
                ALTER TABLE access.acc_active_role_sessions
                    ADD COLUMN IF NOT EXISTS account_id uuid,
                    ADD COLUMN IF NOT EXISTS session_id uuid,
                    ADD COLUMN IF NOT EXISTS user_id uuid,
                    ADD COLUMN IF NOT EXISTS fallback_role_id uuid NULL,
                    ADD COLUMN IF NOT EXISTS active_assignment_id uuid NULL,
                    ADD COLUMN IF NOT EXISTS bound_company_id uuid NULL,
                    ADD COLUMN IF NOT EXISTS role_epoch bigint NOT NULL DEFAULT 1,
                    ADD COLUMN IF NOT EXISTS updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp();
                SQL);
        }
    }

    private function createAssignmentsSharesAndEpochTables(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS access.acc_role_assignments (
                account_id        uuid        NOT NULL,
                id                uuid        NOT NULL DEFAULT pg_catalog.uuidv7(),
                user_id           uuid        NOT NULL,
                role_id           uuid        NOT NULL,
                scope_kind        text        NOT NULL CHECK (scope_kind IN (
                    'account', 'company', 'department_subtree', 'project', 'pipeline', 'resource', 'own'
                )),
                scope_company_id  uuid        NULL,
                scope_ltree       ext.ltree   NULL,
                resource_ref      text        NULL,
                allowed_stage_ids uuid[]      NULL,
                is_active         boolean     NOT NULL DEFAULT true,
                created_at        timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at        timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (account_id, id)
            );
            CREATE INDEX IF NOT EXISTS idx_acc_role_assignments_user_role
                ON access.acc_role_assignments (account_id, user_id, role_id)
                WHERE is_active = true;
            CREATE INDEX IF NOT EXISTS idx_acc_role_assignments_scope_ltree
                ON access.acc_role_assignments
                USING gist (account_id, scope_company_id, scope_ltree ext.gist_ltree_ops(siglen=128));
            CREATE INDEX IF NOT EXISTS idx_acc_role_assignments_resource_ref
                ON access.acc_role_assignments (account_id, resource_ref)
                WHERE resource_ref IS NOT NULL AND is_active = true;

            CREATE TABLE IF NOT EXISTS access.acc_entity_shares (
                account_id      uuid        NOT NULL,
                id              uuid        NOT NULL DEFAULT pg_catalog.uuidv7(),
                company_id      uuid        NOT NULL,
                resource_ref    text        NOT NULL,
                grantee_kind    text        NOT NULL CHECK (grantee_kind IN ('user', 'dept_subtree', 'project_group')),
                grantee_id      text        NOT NULL,
                permission_keys text[]      NOT NULL,
                expires_at      timestamptz NULL,
                created_by      uuid        NOT NULL,
                PRIMARY KEY (account_id, id)
            );
            CREATE INDEX IF NOT EXISTS idx_acc_entity_shares_grantee
                ON access.acc_entity_shares (account_id, company_id, grantee_kind, grantee_id);
            CREATE INDEX IF NOT EXISTS idx_acc_entity_shares_resource
                ON access.acc_entity_shares (account_id, company_id, resource_ref);
            CREATE INDEX IF NOT EXISTS idx_acc_entity_shares_company_resource
                ON access.acc_entity_shares (company_id, account_id, resource_ref);

            CREATE TABLE IF NOT EXISTS access.acc_account_epochs (
                account_id   uuid        PRIMARY KEY,
                policy_epoch bigint      NOT NULL DEFAULT 1 CHECK (policy_epoch >= 1),
                catalog_hash char(16)    NOT NULL,
                updated_at   timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );

            CREATE TABLE IF NOT EXISTS access.acc_subject_epochs (
                account_id     uuid        NOT NULL,
                actor_id       uuid        NOT NULL,
                rev_epoch      bigint      NOT NULL DEFAULT 1 CHECK (rev_epoch >= 1),
                role_epoch     bigint      NOT NULL DEFAULT 1 CHECK (role_epoch >= 1),
                app_seat_epoch bigint      NOT NULL DEFAULT 1 CHECK (app_seat_epoch >= 1),
                updated_at     timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (account_id, actor_id)
            );
            SQL);

        foreach (['acc_role_assignments', 'acc_entity_shares', 'acc_account_epochs', 'acc_subject_epochs'] as $table) {
            $this->applyAccountRls($db, $rls, $table);
        }
    }

    private function applyAccountRls(ConnectionInterface $db, RlsPolicyBuilder $rls, string $table): void
    {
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

    private function updateScopeRankHelper(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION access.scope_rank(p_scope varchar)
            RETURNS smallint
            LANGUAGE sql
            IMMUTABLE
            PARALLEL SAFE
            AS $$
                SELECT CASE p_scope
                    WHEN 'none' THEN 0
                    WHEN 'own' THEN 10
                    WHEN 'assigned_object' THEN 15
                    WHEN 'coassignee' THEN 20
                    WHEN 'department' THEN 30
                    WHEN 'department_tree' THEN 40
                    WHEN 'company' THEN 50
                    WHEN 'holding_subtree' THEN 60
                    WHEN 'holding_all' THEN 70
                    ELSE -1
                END::smallint;
            $$;
            REVOKE ALL ON FUNCTION access.scope_rank(varchar) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION access.scope_rank(varchar)
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            SQL);
    }

    private function installEpochFenceFunctions(ConnectionInterface $db): void
    {
        // Canonical 8-argument SECURITY DEFINER epoch fence (E6.2 §3.1 #8, S07 pinned search_path, S11 fail-closed)
        $db->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION access.verify_epoch_fence_v1(
                p_account_id     uuid,
                p_company_id     uuid,
                p_actor_id       uuid,
                p_active_role_id uuid,
                p_rev_epoch      bigint,
                p_policy_epoch   bigint,
                p_role_epoch     bigint,
                p_app_seat_epoch bigint
            ) RETURNS TABLE (
                matched         boolean,
                actual_rev      bigint,
                actual_policy   bigint,
                actual_role     bigint,
                actual_app_seat bigint,
                actual_role_id  uuid
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, access, pg_temp
            AS $$
            DECLARE
                v_policy      bigint;
                v_rev         bigint;
                v_role        bigint;
                v_seat        bigint;
                v_active_role uuid;
                v_matched     boolean;
            BEGIN
                SELECT ae.policy_epoch
                  INTO v_policy
                  FROM access.acc_account_epochs ae
                 WHERE ae.account_id = p_account_id
                   FOR SHARE;

                SELECT se.rev_epoch, se.role_epoch, se.app_seat_epoch
                  INTO v_rev, v_role, v_seat
                  FROM access.acc_subject_epochs se
                 WHERE se.account_id = p_account_id
                   AND se.actor_id = p_actor_id
                   FOR SHARE;

                SELECT s.active_role_id
                  INTO v_active_role
                  FROM access.acc_active_role_sessions s
                 WHERE s.account_id = p_account_id
                   AND s.user_id = p_actor_id
                   AND (s.bound_company_id IS NULL OR s.bound_company_id = p_company_id)
                 ORDER BY s.updated_at DESC
                 LIMIT 1;

                IF v_policy IS NULL OR v_rev IS NULL OR v_role IS NULL OR v_seat IS NULL THEN
                    RETURN QUERY SELECT
                        false,
                        COALESCE(v_rev, 0::bigint),
                        COALESCE(v_policy, 0::bigint),
                        COALESCE(v_role, 0::bigint),
                        COALESCE(v_seat, 0::bigint),
                        v_active_role;
                    RETURN;
                END IF;

                v_matched := (
                    v_rev = p_rev_epoch
                    AND v_policy = p_policy_epoch
                    AND v_role = p_role_epoch
                    AND v_seat = p_app_seat_epoch
                    AND v_active_role IS NOT DISTINCT FROM p_active_role_id
                );

                RETURN QUERY SELECT
                    v_matched,
                    v_rev,
                    v_policy,
                    v_role,
                    v_seat,
                    v_active_role;
            END;
            $$;

            -- Session-scoped 9-argument overload synchronized with S03 (B07, M11): strict equality + missing_epoch_fence
            CREATE OR REPLACE FUNCTION access.verify_epoch_fence_v1(
                p_account_id              uuid,
                p_session_id              uuid,
                p_company_id              uuid,
                p_actor_id                uuid,
                p_active_role_id          uuid,
                p_expected_rev_epoch      bigint,
                p_expected_policy_epoch   bigint,
                p_expected_role_epoch     bigint,
                p_expected_app_seat_epoch bigint
            ) RETURNS TABLE (
                fence_ok              boolean,
                stale_dimension       varchar(32),
                actual_rev_epoch      bigint,
                actual_policy_epoch   bigint,
                actual_role_epoch     bigint,
                actual_app_seat_epoch bigint
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, access, pg_temp
            AS $$
            DECLARE
                v_policy      bigint;
                v_rev         bigint;
                v_role        bigint;
                v_seat        bigint;
                v_active_role uuid;
            BEGIN
                SELECT ae.policy_epoch
                  INTO v_policy
                  FROM access.acc_account_epochs ae
                 WHERE ae.account_id = p_account_id
                   FOR SHARE;

                SELECT se.rev_epoch, se.role_epoch, se.app_seat_epoch
                  INTO v_rev, v_role, v_seat
                  FROM access.acc_subject_epochs se
                 WHERE se.account_id = p_account_id
                   AND se.actor_id = p_actor_id
                   FOR SHARE;

                SELECT s.active_role_id
                  INTO v_active_role
                  FROM access.acc_active_role_sessions s
                 WHERE s.account_id = p_account_id
                   AND s.session_id = p_session_id
                   AND s.user_id = p_actor_id
                   AND (s.bound_company_id IS NULL OR s.bound_company_id = p_company_id)
                 LIMIT 1;

                IF v_policy IS NULL OR v_rev IS NULL OR v_role IS NULL OR v_seat IS NULL THEN
                    RETURN QUERY SELECT
                        false,
                        'missing_epoch_fence'::varchar(32),
                        COALESCE(v_rev, 0::bigint),
                        COALESCE(v_policy, 0::bigint),
                        COALESCE(v_role, 0::bigint),
                        COALESCE(v_seat, 0::bigint);
                    RETURN;
                END IF;

                IF v_rev <> p_expected_rev_epoch THEN
                    RETURN QUERY SELECT false, 'rev_epoch'::varchar(32), v_rev, v_policy, v_role, v_seat;
                ELSIF v_policy <> p_expected_policy_epoch THEN
                    RETURN QUERY SELECT false, 'policy_epoch'::varchar(32), v_rev, v_policy, v_role, v_seat;
                ELSIF v_role <> p_expected_role_epoch OR v_active_role IS DISTINCT FROM p_active_role_id THEN
                    RETURN QUERY SELECT false, 'role_epoch'::varchar(32), v_rev, v_policy, v_role, v_seat;
                ELSIF v_seat <> p_expected_app_seat_epoch THEN
                    RETURN QUERY SELECT false, 'app_seat_epoch'::varchar(32), v_rev, v_policy, v_role, v_seat;
                ELSE
                    RETURN QUERY SELECT true, NULL::varchar(32), v_rev, v_policy, v_role, v_seat;
                END IF;
            END;
            $$;

            REVOKE ALL ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint) FROM PUBLIC;
            REVOKE ALL ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint) FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint)
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT EXECUTE ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint)
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance;

            DO $$
            DECLARE
                v_role text;
            BEGIN
                FOREACH v_role IN ARRAY ARRAY[
                    'office_files_runtime', 'office_files_worker',
                    'messenger_runtime', 'messenger_worker',
                    'feed_runtime', 'feed_worker',
                    'ai_gateway_runtime', 'ai_gateway_worker'
                ] LOOP
                    IF EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = v_role) THEN
                        EXECUTE pg_catalog.format('GRANT USAGE ON SCHEMA access TO %I', v_role);
                        EXECUTE pg_catalog.format(
                            'GRANT EXECUTE ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint) TO %I',
                            v_role
                        );
                        EXECUTE pg_catalog.format(
                            'GRANT EXECUTE ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint) TO %I',
                            v_role
                        );
                    END IF;
                END LOOP;
            END $$;
            SQL);
    }

    private function installAntiLockoutTriggers(ConnectionInterface $db): void
    {
        // Row-level serialized Anti-Lockout using SELECT ... FOR UPDATE on access.acc_account_epochs (S09, zero session locks).
        $db->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION access.enforce_last_account_owner()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, access, pg_temp
            AS $$
            DECLARE
                v_account_id       uuid;
                v_old_has_cap      boolean;
                v_new_has_cap      boolean;
                v_remaining_owners bigint;
            BEGIN
                IF TG_TABLE_NAME = 'acc_role_assignments' THEN
                    IF NOT (OLD.is_active = true AND OLD.scope_kind = 'account') THEN
                        RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                    END IF;

                    IF TG_OP = 'UPDATE'
                       AND NEW.is_active = true
                       AND NEW.scope_kind = 'account'
                       AND NEW.role_id = OLD.role_id
                       AND NEW.account_id = OLD.account_id THEN
                        RETURN NEW;
                    END IF;

                    SELECT EXISTS (
                        SELECT 1
                          FROM access.acc_role_permissions p
                         WHERE p.role_id = OLD.role_id
                           AND p.permission_key = 'org.account.manage_ownership'
                           AND (p.account_id IS NULL OR p.account_id = OLD.account_id)
                    ) INTO v_old_has_cap;

                    IF NOT v_old_has_cap THEN
                        RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                    END IF;

                    IF TG_OP = 'UPDATE'
                       AND NEW.is_active = true
                       AND NEW.scope_kind = 'account'
                       AND NEW.account_id = OLD.account_id THEN
                        SELECT EXISTS (
                            SELECT 1
                              FROM access.acc_role_permissions p
                             WHERE p.role_id = NEW.role_id
                               AND p.permission_key = 'org.account.manage_ownership'
                               AND (p.account_id IS NULL OR p.account_id = NEW.account_id)
                        ) INTO v_new_has_cap;

                        IF v_new_has_cap THEN
                            RETURN NEW;
                        END IF;
                    END IF;

                    -- Serialize concurrent ownership removals via row lock on the account epoch anchor (S09).
                    PERFORM 1
                       FROM access.acc_account_epochs ae
                      WHERE ae.account_id = OLD.account_id
                        FOR UPDATE;

                    SELECT pg_catalog.count(DISTINCT a.user_id)
                      INTO v_remaining_owners
                      FROM access.acc_role_assignments a
                      JOIN access.acc_role_permissions p
                        ON p.role_id = a.role_id
                       AND (p.account_id IS NULL OR p.account_id = a.account_id)
                     WHERE a.account_id = OLD.account_id
                       AND a.id <> OLD.id
                       AND a.is_active = true
                       AND a.scope_kind = 'account'
                       AND p.permission_key = 'org.account.manage_ownership';

                    IF v_remaining_owners < 1 THEN
                        RAISE EXCEPTION USING
                            ERRCODE = 'P0001',
                            MESSAGE = 'access.last_account_owner_protected';
                    END IF;

                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END IF;

                -- Triggered on access.acc_role_permissions / access.role_permissions
                IF OLD.permission_key <> 'org.account.manage_ownership' THEN
                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END IF;

                IF TG_OP = 'UPDATE' AND NEW.permission_key = 'org.account.manage_ownership' AND NEW.role_id = OLD.role_id THEN
                    RETURN NEW;
                END IF;

                FOR v_account_id IN
                    SELECT DISTINCT a.account_id
                      FROM access.acc_role_assignments a
                     WHERE a.role_id = OLD.role_id
                       AND a.is_active = true
                       AND a.scope_kind = 'account'
                       AND (OLD.account_id IS NULL OR a.account_id = OLD.account_id)
                LOOP
                    PERFORM 1
                       FROM access.acc_account_epochs ae
                      WHERE ae.account_id = v_account_id
                        FOR UPDATE;

                    SELECT pg_catalog.count(DISTINCT a.user_id)
                      INTO v_remaining_owners
                      FROM access.acc_role_assignments a
                      JOIN access.acc_role_permissions p
                        ON p.role_id = a.role_id
                       AND (p.account_id IS NULL OR p.account_id = a.account_id)
                     WHERE a.account_id = v_account_id
                       AND a.is_active = true
                       AND a.scope_kind = 'account'
                       AND a.role_id <> OLD.role_id
                       AND p.permission_key = 'org.account.manage_ownership';

                    IF v_remaining_owners < 1 THEN
                        RAISE EXCEPTION USING
                            ERRCODE = 'P0001',
                            MESSAGE = 'access.last_account_owner_protected';
                    END IF;
                END LOOP;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$;

            REVOKE ALL ON FUNCTION access.enforce_last_account_owner() FROM PUBLIC;

            DROP TRIGGER IF EXISTS trg_acc_role_assignments_enforce_last_owner ON access.acc_role_assignments;
            CREATE TRIGGER trg_acc_role_assignments_enforce_last_owner
                BEFORE UPDATE OR DELETE ON access.acc_role_assignments
                FOR EACH ROW EXECUTE FUNCTION access.enforce_last_account_owner();
            SQL);

        $permTable = $this->relationKind($db, 'access', 'role_permissions') === 'r'
            ? 'access.role_permissions'
            : 'access.acc_role_permissions';

        $db->unprepared(sprintf(
            'DROP TRIGGER IF EXISTS trg_acc_role_permissions_enforce_last_owner ON %1$s;
             CREATE TRIGGER trg_acc_role_permissions_enforce_last_owner
                 BEFORE UPDATE OR DELETE ON %1$s
                 FOR EACH ROW EXECUTE FUNCTION access.enforce_last_account_owner();',
            $permTable,
        ));

        // Optional deferred constraint trigger on org.memberships (S03 sync note 3) when table exists.
        if ($this->relationKind($db, 'org', 'memberships') === 'r') {
            $db->unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION access.enforce_last_account_owner_membership()
                RETURNS trigger
                LANGUAGE plpgsql
                SECURITY DEFINER
                SET search_path = pg_catalog, access, org, pg_temp
                AS $$
                DECLARE
                    v_has_assignments  boolean;
                    v_remaining_owners bigint;
                BEGIN
                    IF TG_OP = 'UPDATE' AND NEW.status = 'active' THEN
                        RETURN NULL;
                    END IF;

                    SELECT EXISTS (
                        SELECT 1
                          FROM access.acc_role_assignments a
                         WHERE a.account_id = OLD.account_id
                           AND a.is_active = true
                           AND a.scope_kind = 'account'
                    ) INTO v_has_assignments;

                    IF NOT v_has_assignments THEN
                        RETURN NULL;
                    END IF;

                    PERFORM 1
                       FROM access.acc_account_epochs ae
                      WHERE ae.account_id = OLD.account_id
                        FOR UPDATE;

                    SELECT pg_catalog.count(DISTINCT a.user_id)
                      INTO v_remaining_owners
                      FROM access.acc_role_assignments a
                      JOIN access.acc_role_permissions p
                        ON p.role_id = a.role_id
                       AND (p.account_id IS NULL OR p.account_id = a.account_id)
                      JOIN org.memberships m
                        ON m.account_id = a.account_id
                       AND m.user_id = a.user_id
                     WHERE a.account_id = OLD.account_id
                       AND a.is_active = true
                       AND a.scope_kind = 'account'
                       AND p.permission_key = 'org.account.manage_ownership'
                       AND m.status = 'active';

                    IF v_remaining_owners < 1 THEN
                        RAISE EXCEPTION USING
                            ERRCODE = 'P0001',
                            MESSAGE = 'access.last_account_owner_protected';
                    END IF;

                    RETURN NULL;
                END;
                $$;

                REVOKE ALL ON FUNCTION access.enforce_last_account_owner_membership() FROM PUBLIC;

                DROP TRIGGER IF EXISTS trg_org_memberships_enforce_last_owner ON org.memberships;
                CREATE CONSTRAINT TRIGGER trg_org_memberships_enforce_last_owner
                    AFTER UPDATE OF status OR DELETE ON org.memberships
                    DEFERRABLE INITIALLY DEFERRED
                    FOR EACH ROW EXECUTE FUNCTION access.enforce_last_account_owner_membership();
                SQL);
        }
    }

    private function relationKind(ConnectionInterface $db, string $schema, string $name): ?string
    {
        $row = $db->selectOne(<<<'SQL'
            SELECT c.relkind
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ?
            SQL, [$schema, $name], false);

        if ($row === null || !isset($row->relkind)) {
            return null;
        }

        return (string) $row->relkind;
    }
};
