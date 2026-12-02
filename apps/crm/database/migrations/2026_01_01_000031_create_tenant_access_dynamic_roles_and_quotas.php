<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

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

    private const array TRIGGER_FUNCTIONS = [
        'trg_acc_roles_check_company_change', 'trg_acc_roles_invalidate_sessions', 'trg_acc_role_permissions_guard',
        'trg_acc_ura_prevent_last_owner', 'trg_acc_ura_change',
    ];


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = DB::connection($this->getConnection());
        $initialRole = $this->assertTarget($db);

        $db->unprepared("SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '60s';");
        $schemaOwner = $db->scalar("SELECT pg_catalog.pg_get_userbyid(nspowner) FROM pg_catalog.pg_namespace WHERE nspname = 'access'", [], false);
        if ($schemaOwner === null) {
            $db->statement('CREATE SCHEMA access AUTHORIZATION crm_core_owner');
        } elseif ($schemaOwner !== 'crm_core_owner') {
            throw new RuntimeException('The access schema must belong to crm_core_owner.');
        }
        $db->unprepared(<<<'SQL'
            SET LOCAL ROLE crm_core_owner;
            REVOKE ALL ON SCHEMA access FROM PUBLIC;
            GRANT USAGE ON SCHEMA access TO crm_core_runtime, crm_core_worker, crm_core_maintenance,
                crm_core_migrator, org_tree_reader, flexcrm_archiver, flexcrm_replicator;
            CREATE FUNCTION access.scope_rank(p_scope varchar) RETURNS smallint
            LANGUAGE sql IMMUTABLE PARALLEL SAFE AS $$
                SELECT CASE p_scope WHEN 'none' THEN 0 WHEN 'own' THEN 10 WHEN 'coassignee' THEN 20
                    WHEN 'department' THEN 30 WHEN 'department_tree' THEN 40 WHEN 'company' THEN 50
                    WHEN 'holding_subtree' THEN 60 WHEN 'holding_all' THEN 70 ELSE -1 END::smallint;
            $$;
            GRANT EXECUTE ON FUNCTION access.scope_rank(varchar)
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator, org_tree_reader;
            SQL);
        $this->createTables($db);
        $this->installPolicies($db);
        $this->installTriggers($db);
        $db->selectOne("SELECT pg_catalog.set_config('role', ?, true)", [$initialRole], false);
        // The golden template builder transfers these same functions in its DBA pass.
        if ($db->scalar("SELECT pg_catalog.pg_has_role(current_user, 'org_tree_reader', 'SET')", [], false) === true) {
            $db->statement('GRANT CREATE ON SCHEMA access TO org_tree_reader');
            foreach (self::TRIGGER_FUNCTIONS as $function) {
                $db->statement("ALTER FUNCTION access.{$function}() OWNER TO org_tree_reader");
            }
            $db->statement('REVOKE CREATE ON SCHEMA access FROM org_tree_reader');
        }
    }

    private function assertTarget(Connection $db): string
    {
        $direct = DB::connection('tenant_direct');
        foreach (['driver', 'host', 'port', 'database'] as $key) {
            if ($direct->getConfig($key) !== $db->getConfig($key)) {
                throw new RuntimeException('Access bootstrap must target the configured tenant migration database.');
            }
        }
        $expectedBinding = $db->getConfig('tenant_binding') ?? $direct->getConfig('tenant_binding');
        $targetInfo = $db->selectOne(<<<'SQL'
            SELECT pg_catalog.current_setting('role') AS role_name,
                   pg_catalog.has_table_privilege(current_user, c.oid, 'SELECT') AS binding_readable
            FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relname = 'tenant_binding' AND c.relkind = 'r'
              AND pg_catalog.current_database() = ?
              AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
            SQL, [$direct->getDatabaseName()], false);
        if ($db->transactionLevel() === 0 || $targetInfo === null) {
            throw new RuntimeException('Access schema installation requires a transaction on the configured PostgreSQL 19 tenant database.');
        }
        if (($expectedBinding !== null || $targetInfo->binding_readable) && $db->scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT FROM public.tenant_binding AS b WHERE b.singleton
                  AND b.owner_id = 'tenant-postgres' AND b.protocol IN ('tenant.binding/1', 'tenant-postgres/v1')
                  AND b.resource_ref <> '' AND b.incarnation <> '' AND b.recovery_generation <> ''
                  AND pg_catalog.to_jsonb(b) @> ?::jsonb
            )
            SQL, [json_encode($expectedBinding ?? (object) [], JSON_THROW_ON_ERROR)], false) !== true) {
            throw new RuntimeException('The access schema migration tenant binding did not match.');
        }
        return $targetInfo->role_name;
    }

    private function createTables(Connection $db): void
    {
        // acc_quota_counters is created by the existing Class C migration in the same batch.
        $db->unprepared(<<<'SQL'
            CREATE TABLE access.acc_roles (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), company_id uuid,
                code varchar(64) NOT NULL CHECK (code COLLATE "C" ~ '^[a-z][a-z0-9_]{1,63}$'),
                name varchar(160) NOT NULL, description text, azguard_panel varchar(64) NOT NULL DEFAULT 'crm',
                is_system boolean NOT NULL DEFAULT false, is_archived boolean NOT NULL DEFAULT false,
                cloned_from_role_id uuid REFERENCES access.acc_roles (id) ON DELETE SET NULL,
                role_revision bigint NOT NULL DEFAULT 1 CHECK (role_revision >= 1),
                scope_ceiling varchar(24) NOT NULL CHECK (access.scope_rank(scope_ceiling) >= 0),
                hierarchy_rank smallint NOT NULL DEFAULT 100 CHECK (hierarchy_rank BETWEEN 0 AND 1000),
                created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
                CHECK (NOT is_system OR (company_id IS NULL AND NOT is_archived AND deleted_at IS NULL))
            );
            CREATE UNIQUE INDEX uq_acc_roles_system_code ON access.acc_roles (code)
                WHERE company_id IS NULL AND deleted_at IS NULL;
            CREATE UNIQUE INDEX uq_acc_roles_company_code ON access.acc_roles (company_id, code)
                WHERE company_id IS NOT NULL AND deleted_at IS NULL;
            CREATE TABLE access.acc_role_permissions (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                role_id uuid NOT NULL REFERENCES access.acc_roles (id) ON DELETE CASCADE, company_id uuid,
                module_key varchar(48) NOT NULL, entity_key varchar(64) NOT NULL, action varchar(48) NOT NULL,
                permission_key varchar(160) NOT NULL,
                effect text NOT NULL DEFAULT 'allow' CHECK (effect IN ('allow', 'deny')),
                data_scope varchar(24) NOT NULL CHECK (access.scope_rank(data_scope) >= 0),
                stage_scope_json jsonb CHECK (jsonb_typeof(stage_scope_json) = 'object'),
                field_policy_json jsonb NOT NULL DEFAULT '{}' CHECK (jsonb_typeof(field_policy_json) = 'object'),
                condition_json jsonb CHECK (jsonb_typeof(condition_json) = 'object'),
                created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT chk_acc_role_perms_key_no_wildcards CHECK (
                    permission_key COLLATE "C" ~ '^[a-z][a-z0-9_]*(\.[a-z0-9_]+){1,4}$'
                    AND permission_key NOT IN ('ai.*', 'ai.**') AND permission_key !~ '\*'
                ),
                UNIQUE (role_id, permission_key)
            );
            CREATE INDEX idx_acc_role_permissions_lookup ON access.acc_role_permissions (role_id, module_key, entity_key);
            CREATE INDEX idx_acc_role_permissions_company ON access.acc_role_permissions (company_id);
            CREATE TABLE access.acc_user_role_assignments (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                principal_type text NOT NULL CHECK (principal_type IN ('user', 'api_key', 'agent')),
                principal_id uuid NOT NULL, role_id uuid NOT NULL REFERENCES access.acc_roles (id) ON DELETE RESTRICT,
                company_id uuid NOT NULL, department_id uuid, is_default boolean NOT NULL DEFAULT false, expires_at timestamptz,
                origin text NOT NULL DEFAULT 'manual' CHECK (origin IN ('manual', 'system_bootstrap', 'provisioning', 'sso_sync', 'delegation')),
                granted_by_principal_id uuid, revoked_at timestamptz, meta jsonb NOT NULL DEFAULT '{}',
                created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (id, company_id, principal_type, principal_id, role_id),
                CHECK (NOT (is_default AND revoked_at IS NOT NULL)),
                CHECK (principal_type <> 'api_key' OR revoked_at IS NOT NULL OR is_default)
            );
            CREATE UNIQUE INDEX uq_acc_ura_active_assignment ON access.acc_user_role_assignments (
                company_id, principal_type, principal_id, role_id, coalesce(department_id, '00000000-0000-0000-0000-000000000000'::uuid)
            ) WHERE revoked_at IS NULL;
            CREATE UNIQUE INDEX uq_acc_ura_single_default ON access.acc_user_role_assignments (company_id, principal_type, principal_id)
                WHERE is_default AND revoked_at IS NULL;
            CREATE UNIQUE INDEX uq_acc_ura_api_key_single_active ON access.acc_user_role_assignments (company_id, principal_id)
                WHERE principal_type = 'api_key' AND revoked_at IS NULL;
            CREATE INDEX idx_acc_ura_role ON access.acc_user_role_assignments (role_id, company_id);
            CREATE TABLE access.acc_active_role_sessions (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), session_key varchar(128) NOT NULL,
                channel text NOT NULL CHECK (channel IN ('web_session', 'api_key', 'oauth_token', 'ws_reverb', 'mcp_session', 'queue_job')),
                principal_type text NOT NULL, principal_id uuid NOT NULL, company_id uuid NOT NULL,
                active_role_id uuid NOT NULL, assignment_id uuid NOT NULL,
                bound_role_revision bigint NOT NULL DEFAULT 1 CHECK (bound_role_revision >= 1),
                session_epoch bigint NOT NULL DEFAULT 1 CHECK (session_epoch >= 1),
                switched_at timestamptz NOT NULL DEFAULT now(), expires_at timestamptz, last_seen_at timestamptz NOT NULL DEFAULT now(),
                invalidated_at timestamptz, invalidation_reason text CHECK (
                    invalidation_reason IN ('assignment_revoked', 'role_archived', 'role_deleted', 'admin_force_logout')
                ), client_meta jsonb NOT NULL DEFAULT '{}',
                UNIQUE (session_key, channel),
                FOREIGN KEY (assignment_id, company_id, principal_type, principal_id, active_role_id)
                    REFERENCES access.acc_user_role_assignments (id, company_id, principal_type, principal_id, role_id) ON DELETE RESTRICT
            );
            CREATE INDEX idx_acc_ars_active_assignment ON access.acc_active_role_sessions (assignment_id) WHERE invalidated_at IS NULL;
            CREATE INDEX idx_acc_ars_active_role ON access.acc_active_role_sessions (active_role_id) WHERE invalidated_at IS NULL;
            CREATE INDEX idx_acc_ars_principal ON access.acc_active_role_sessions (company_id, principal_type, principal_id);
            CREATE TABLE access.acc_resource_acls (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), company_id uuid NOT NULL,
                resource_type varchar(48) NOT NULL, resource_id uuid NOT NULL,
                subject_type varchar(24) NOT NULL CHECK (subject_type IN ('user', 'role', 'department', 'group')),
                subject_id uuid NOT NULL, access_level varchar(24) NOT NULL, granted_by uuid NOT NULL, expires_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (company_id, resource_type, resource_id, subject_type, subject_id)
            );
            CREATE INDEX idx_acc_resource_acls_subject ON access.acc_resource_acls (company_id, subject_type, subject_id, resource_type);
            CREATE TABLE access.acc_node_ancestors (
                company_id uuid NOT NULL, resource_type varchar(48) NOT NULL, ancestor_id uuid NOT NULL, descendant_id uuid NOT NULL,
                depth smallint NOT NULL CHECK (depth >= 0 AND (depth = 0) = (ancestor_id = descendant_id)),
                PRIMARY KEY (company_id, resource_type, ancestor_id, descendant_id)
            );
            CREATE INDEX idx_acc_node_ancestors_desc ON access.acc_node_ancestors (company_id, resource_type, descendant_id);
            CREATE TABLE access.acc_epoch_fence (
                principal_type text NOT NULL CHECK (
                    principal_type IN ('user', 'api_key', 'agent') OR (principal_type = 'owner_guard' AND principal_id = company_id)
                ),
                principal_id uuid NOT NULL, company_id uuid NOT NULL,
                access_epoch bigint NOT NULL DEFAULT 1 CHECK (access_epoch >= 1),
                org_scope_epoch bigint NOT NULL DEFAULT 1 CHECK (org_scope_epoch >= 1),
                updated_at timestamptz NOT NULL DEFAULT now(), PRIMARY KEY (principal_type, principal_id, company_id)
            );
            CREATE INDEX idx_acc_epoch_fence_company ON access.acc_epoch_fence (company_id);
            SQL);
    }

    private function installPolicies(Connection $db): void
    {
        $account = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
        $mode = "(SELECT pg_catalog.current_setting('flexcrm.company_mode', true))";
        $visible = "company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])";
        $active = "(company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND {$visible})";
        $regular = 'crm_core_runtime, crm_core_worker, crm_core_owner';
        $system = 'crm_core_maintenance, crm_core_migrator';
        foreach (['acc_roles', 'acc_role_permissions', 'acc_user_role_assignments', 'acc_active_role_sessions',
            'acc_resource_acls', 'acc_node_ancestors', 'acc_epoch_fence'] as $table) {
            $shared = in_array($table, ['acc_roles', 'acc_role_permissions'], true);
            $read = $shared ? "({$visible} OR company_id IS NULL)" : $visible;
            $write = $shared ? "({$active} OR (company_id IS NULL AND {$mode} = 'holding_all'))" : $active;
            $fence = $table === 'acc_epoch_fence' ? " AND principal_type <> 'owner_guard'" : '';
            $systemWrite = "{$mode} = 'system'{$fence}";
            $db->unprepared(<<<SQL
                ALTER TABLE access.{$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE access.{$table} FORCE ROW LEVEL SECURITY;
                REVOKE ALL ON access.{$table} FROM PUBLIC;
                GRANT SELECT, INSERT, UPDATE, DELETE ON access.{$table} TO crm_core_runtime, crm_core_worker, {$system};
                GRANT MAINTAIN ON TABLE access.{$table} TO crm_core_maintenance;
                GRANT SELECT ON access.{$table} TO flexcrm_archiver, flexcrm_replicator;
                CREATE POLICY p_{$table}_select ON access.{$table} FOR SELECT TO {$regular} USING ({$account} AND {$read}{$fence});
                CREATE POLICY p_{$table}_insert ON access.{$table} FOR INSERT TO {$regular} WITH CHECK ({$account} AND {$write}{$fence});
                CREATE POLICY p_{$table}_update ON access.{$table} FOR UPDATE TO {$regular}
                    USING ({$account} AND {$write}{$fence}) WITH CHECK ({$account} AND {$write}{$fence});
                CREATE POLICY p_{$table}_delete ON access.{$table} FOR DELETE TO {$regular} USING ({$account} AND {$write}{$fence});
                CREATE POLICY p_{$table}_system ON access.{$table} AS PERMISSIVE FOR ALL TO crm_core_maintenance USING ({$systemWrite}) WITH CHECK ({$systemWrite});
                SQL);
        }
        $db->unprepared(<<<'SQL'
            CREATE POLICY p_acc_roles_system_insert ON access.acc_roles AS RESTRICTIVE FOR INSERT
                TO crm_core_runtime, crm_core_worker, crm_core_owner, crm_core_maintenance, crm_core_migrator
                WITH CHECK (NOT is_system OR (
                    (SELECT current_user) IN ('crm_core_maintenance', 'crm_core_migrator')
                    AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'
                    AND (SELECT pg_catalog.current_setting('flexcrm.allow_system_seed', true)) = 'on'
                ));
            GRANT SELECT ON access.acc_roles, access.acc_role_permissions, access.acc_user_role_assignments,
                access.acc_active_role_sessions, access.acc_epoch_fence TO org_tree_reader;
            GRANT UPDATE (role_revision, updated_at) ON access.acc_roles TO org_tree_reader;
            GRANT UPDATE (invalidated_at, invalidation_reason, session_epoch) ON access.acc_active_role_sessions TO org_tree_reader;
            GRANT INSERT, UPDATE (access_epoch, updated_at) ON access.acc_epoch_fence TO org_tree_reader;
            SQL);
    }

    private function installTriggers(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION access.trg_acc_roles_check_company_change() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, access, pg_temp AS $$
            BEGIN
                IF (OLD.is_system OR (TG_OP = 'UPDATE' AND NEW.is_system)) AND (
                    COALESCE(NULLIF(current_setting('role', true), 'none'), session_user::text) NOT IN ('crm_core_maintenance', 'crm_core_migrator')
                    OR current_setting('flexcrm.company_mode', true) IS DISTINCT FROM 'system'
                    OR current_setting('flexcrm.allow_system_seed', true) IS DISTINCT FROM 'on'
                ) THEN
                    RAISE EXCEPTION 'system_role_immutable' USING ERRCODE = '42501';
                END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                IF ROW(NEW.id, NEW.company_id, NEW.is_system) IS DISTINCT FROM ROW(OLD.id, OLD.company_id, OLD.is_system)
                    OR (OLD.is_system AND NEW.code IS DISTINCT FROM OLD.code) THEN
                    RAISE EXCEPTION 'role_identity_immutable' USING ERRCODE = '23514';
                END IF;
                IF access.scope_rank(NEW.scope_ceiling) < access.scope_rank(OLD.scope_ceiling) AND EXISTS (
                    SELECT FROM access.acc_role_permissions p WHERE p.role_id = OLD.id
                      AND access.scope_rank(p.data_scope) > access.scope_rank(NEW.scope_ceiling)
                ) THEN
                    RAISE EXCEPTION 'scope_ceiling_below_existing_permission' USING ERRCODE = '23514';
                END IF;
                NEW.role_revision := OLD.role_revision + 1;
                NEW.updated_at := clock_timestamp();
                RETURN NEW;
            END;
            $$;
            CREATE FUNCTION access.trg_acc_roles_invalidate_sessions() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, access, pg_temp AS $$
            BEGIN
                UPDATE access.acc_epoch_fence f SET access_epoch = f.access_epoch + 1, updated_at = clock_timestamp()
                WHERE (f.principal_type, f.principal_id, f.company_id) IN (
                    SELECT a.principal_type, a.principal_id, a.company_id FROM access.acc_user_role_assignments a
                    WHERE a.role_id = NEW.id AND a.revoked_at IS NULL
                );
                UPDATE access.acc_active_role_sessions SET invalidated_at = clock_timestamp(),
                    invalidation_reason = CASE WHEN NEW.deleted_at IS NOT NULL THEN 'role_deleted' ELSE 'role_archived' END,
                    session_epoch = session_epoch + 1
                WHERE active_role_id = NEW.id AND invalidated_at IS NULL;
                RETURN NULL;
            END;
            $$;
            CREATE FUNCTION access.trg_acc_role_permissions_guard() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, access, pg_temp AS $$
            DECLARE
                parent_role access.acc_roles%ROWTYPE;
                target_role uuid := CASE WHEN TG_OP = 'DELETE' THEN OLD.role_id ELSE NEW.role_id END;
            BEGIN
                IF TG_OP = 'UPDATE' AND NEW.role_id IS DISTINCT FROM OLD.role_id THEN
                    RAISE EXCEPTION 'permission_role_immutable' USING ERRCODE = '23514';
                END IF;
                SELECT * INTO parent_role FROM access.acc_roles WHERE id = target_role FOR NO KEY UPDATE;
                IF NOT FOUND THEN
                    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF; -- Parent ON DELETE CASCADE.
                    RAISE EXCEPTION 'permission_role_missing' USING ERRCODE = '23503';
                END IF;
                IF parent_role.is_system AND (
                    COALESCE(NULLIF(current_setting('role', true), 'none'), session_user::text) NOT IN ('crm_core_maintenance', 'crm_core_migrator')
                    OR current_setting('flexcrm.company_mode', true) IS DISTINCT FROM 'system'
                    OR current_setting('flexcrm.allow_system_seed', true) IS DISTINCT FROM 'on'
                ) THEN
                    RAISE EXCEPTION 'system_role_permissions_immutable' USING ERRCODE = '42501';
                END IF;
                IF TG_OP <> 'DELETE' THEN
                    IF access.scope_rank(NEW.data_scope) > access.scope_rank(parent_role.scope_ceiling) THEN
                        RAISE EXCEPTION 'permission_scope_exceeds_ceiling' USING ERRCODE = '23514';
                    END IF;
                    NEW.company_id := parent_role.company_id;
                    NEW.updated_at := clock_timestamp();
                END IF;
                UPDATE access.acc_roles SET role_revision = role_revision + 1 WHERE id = target_role;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE FUNCTION access.trg_acc_ura_prevent_last_owner() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, access, pg_temp AS $$
            DECLARE
                company uuid := CASE WHEN TG_OP = 'INSERT' THEN NEW.company_id ELSE OLD.company_id END;
                owner_role uuid;
            BEGIN
                SELECT id INTO owner_role FROM access.acc_roles WHERE is_system AND code = 'company_owner';
                IF owner_role IS DISTINCT FROM (CASE WHEN TG_OP = 'INSERT' THEN NEW.role_id ELSE OLD.role_id END) THEN RETURN NULL; END IF;
                PERFORM pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended('acc:owner_lockout:' || company::text, 6201));
                IF NOT EXISTS (SELECT FROM org.org_companies WHERE id = company AND deleted_at IS NULL) THEN RETURN NULL; END IF;
                -- The shared row also forces a serialization failure for a stale repeatable-read snapshot.
                INSERT INTO access.acc_epoch_fence AS f (principal_type, principal_id, company_id)
                VALUES ('owner_guard', company, company)
                ON CONFLICT (principal_type, principal_id, company_id) DO UPDATE
                    SET access_epoch = f.access_epoch + 1, updated_at = clock_timestamp();
                IF NOT EXISTS (
                    SELECT FROM access.acc_user_role_assignments WHERE company_id = company AND role_id = owner_role
                      AND principal_type = 'user' AND revoked_at IS NULL AND expires_at IS NULL
                ) THEN
                    RAISE EXCEPTION 'lockout_prevented.last_company_owner' USING ERRCODE = 'P0001';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE FUNCTION access.trg_acc_ura_change() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, access, pg_temp AS $$
            DECLARE
                assignment access.acc_user_role_assignments%ROWTYPE;
                parent_role access.acc_roles%ROWTYPE;
            BEGIN
                IF TG_OP = 'UPDATE' AND ROW(NEW.id, NEW.company_id, NEW.principal_type, NEW.principal_id, NEW.role_id)
                    IS DISTINCT FROM ROW(OLD.id, OLD.company_id, OLD.principal_type, OLD.principal_id, OLD.role_id) THEN
                    RAISE EXCEPTION 'assignment_identity_immutable' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'INSERT' OR (TG_OP = 'UPDATE' AND OLD.revoked_at IS NOT NULL AND NEW.revoked_at IS NULL) THEN
                    SELECT * INTO parent_role FROM access.acc_roles WHERE id = NEW.role_id FOR SHARE;
                    IF NOT FOUND OR (parent_role.company_id IS NOT NULL AND parent_role.company_id <> NEW.company_id)
                        OR parent_role.is_archived OR parent_role.deleted_at IS NOT NULL THEN
                        RAISE EXCEPTION 'assignment_role_unavailable' USING ERRCODE = '23514';
                    END IF;
                END IF;
                IF TG_OP = 'DELETE' THEN assignment := OLD; ELSE assignment := NEW; END IF;
                INSERT INTO access.acc_epoch_fence AS f (principal_type, principal_id, company_id)
                VALUES (assignment.principal_type, assignment.principal_id, assignment.company_id)
                ON CONFLICT (principal_type, principal_id, company_id) DO UPDATE
                    SET access_epoch = f.access_epoch + 1, updated_at = clock_timestamp();
                IF TG_OP = 'DELETE' OR (TG_OP = 'UPDATE' AND OLD.revoked_at IS NULL AND NEW.revoked_at IS NOT NULL) THEN
                    UPDATE access.acc_active_role_sessions SET invalidated_at = clock_timestamp(),
                        invalidation_reason = 'assignment_revoked', session_epoch = session_epoch + 1
                    WHERE assignment_id = OLD.id AND invalidated_at IS NULL;
                END IF;
                RETURN NULL;
            END;
            $$;
            SQL);
        foreach (self::TRIGGER_FUNCTIONS as $function) {
            $db->unprepared("REVOKE ALL ON FUNCTION access.{$function}() FROM PUBLIC;
                GRANT EXECUTE ON FUNCTION access.{$function}() TO crm_core_owner, crm_core_migrator;");
        }
        $db->unprepared(<<<'SQL'
            CREATE TRIGGER acc_roles_protect_system_trg BEFORE UPDATE OR DELETE ON access.acc_roles
                FOR EACH ROW EXECUTE FUNCTION access.trg_acc_roles_check_company_change();
            CREATE TRIGGER acc_roles_invalidate_sessions_trg AFTER UPDATE OF is_archived, deleted_at ON access.acc_roles
                FOR EACH ROW WHEN ((NEW.is_archived AND NOT OLD.is_archived) OR (NEW.deleted_at IS NOT NULL AND OLD.deleted_at IS NULL))
                EXECUTE FUNCTION access.trg_acc_roles_invalidate_sessions();
            CREATE TRIGGER acc_role_permissions_guard_trg BEFORE INSERT OR UPDATE OR DELETE ON access.acc_role_permissions
                FOR EACH ROW EXECUTE FUNCTION access.trg_acc_role_permissions_guard();
            CREATE CONSTRAINT TRIGGER acc_ura_prevent_last_owner_trg
                AFTER INSERT OR UPDATE OF revoked_at, expires_at, role_id, company_id, principal_id OR DELETE ON access.acc_user_role_assignments
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION access.trg_acc_ura_prevent_last_owner();
            CREATE TRIGGER acc_ura_change_trg AFTER INSERT OR UPDATE OR DELETE ON access.acc_user_role_assignments
                FOR EACH ROW EXECUTE FUNCTION access.trg_acc_ura_change();
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = DB::connection($this->getConnection());
        $db->unprepared('DROP TABLE access.acc_active_role_sessions, access.acc_user_role_assignments, access.acc_role_permissions,
            access.acc_roles, access.acc_epoch_fence, access.acc_node_ancestors, access.acc_resource_acls');
        foreach (self::TRIGGER_FUNCTIONS as $function) {
            $db->statement("DROP FUNCTION access.{$function}()");
        }
        $db->statement('DROP FUNCTION access.scope_rank(varchar)');
    }
};
