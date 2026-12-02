<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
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
        return 'tasks';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    private const array HELPERS = [
        'claim_wakeup_batch_v1(text, text[], integer, integer)',
        'renew_wakeup_lease_v1(uuid, text, bigint, integer)',
        'complete_wakeup_v1(uuid, text, bigint, text, timestamptz, text)',
    ];



    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = $this->connection();
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            DO $$
            BEGIN
                IF pg_catalog.to_regnamespace('tasks') IS NULL THEN
                    CREATE SCHEMA tasks AUTHORIZATION crm_core_owner;
                END IF;
            END;
            $$;
            SET LOCAL ROLE crm_core_owner;
            REVOKE ALL ON SCHEMA tasks FROM PUBLIC;
            GRANT USAGE ON SCHEMA tasks TO crm_core_runtime, crm_core_worker,
                crm_core_migrator, crm_core_maintenance, org_tree_reader;
            SQL);
        $types = "'".implode("', '", WakeupTypeRegistry::values())."'";
        $this->createWakeups($db, $types);
        $this->createViews($db);
        $wireSql = (string) preg_replace(
            '/\bCREATE\s+POLICY\s+wire_account_isolation\b.*?;/is',
            '',
            (new WireCommandStore('tasks', 'tasks_wire_commands', false))->schemaSql('flexcrm.account_id'),
        );
        $db->unprepared($wireSql);
        $wireScope = "account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)";
        $rls->forTable('tasks_wire_commands', 'tasks_wire')
            ->forRuntimeRoles(['crm_core_runtime'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->allowDelete(false)
            ->withCustomPredicates(
                select: $wireScope,
                insert: $wireScope,
                updateUsing: $wireScope,
                updateCheck: $wireScope,
                delete: $wireScope,
            )
            ->applyToTable();
        $db->unprepared(<<<'SQL'
            REVOKE ALL ON tasks.tasks_wire_commands FROM crm_core_worker;
            GRANT SELECT ON tasks.tasks_wire_commands TO flexcrm_archiver, flexcrm_replicator;
            SQL);
        // Ordinary provisioning seals these functions until the existing DBA definer bootstrap transfers ownership.
        $privileged = $db->scalar("SELECT pg_catalog.pg_has_role(session_user, 'org_tree_reader', 'SET')", [], false) === true;
        if ($privileged) {
            $db->unprepared('GRANT CREATE ON SCHEMA tasks TO org_tree_reader; SET LOCAL ROLE org_tree_reader');
        }
        $this->createHelpers($db, $types);
        foreach (self::HELPERS as $helper) {
            $db->unprepared("REVOKE ALL ON FUNCTION tasks.{$helper} FROM PUBLIC, crm_core_runtime, crm_core_worker");
            if ($privileged) {
                $db->unprepared("GRANT EXECUTE ON FUNCTION tasks.{$helper} TO crm_core_worker");
            }
        }
        if ($privileged) {
            $db->unprepared('SET LOCAL ROLE crm_core_owner; REVOKE CREATE ON SCHEMA tasks FROM org_tree_reader');
        }
        $db->unprepared('RESET ROLE');
    }

    private function connection(): Connection
    {
        $db = DB::connection($this->getConnection());
        if ($db->transactionLevel() !== 1 || !$db->scalar(
            "SELECT pg_catalog.current_setting('server_version_num')::int / 10000 = 19", [], false,
        )) {
            throw new RuntimeException('Wakeup migration requires a PostgreSQL 19 transaction.');
        }

        return $db;
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = $this->connection();
        $db->unprepared('SET LOCAL ROLE crm_core_owner');
        foreach (self::HELPERS as $helper) {
            $db->unprepared("DROP FUNCTION tasks.{$helper}");
        }
        $db->unprepared(<<<'SQL'
            SET LOCAL ROLE crm_core_owner;
            DROP TABLE tasks.tasks_wire_commands, tasks.sys_saved_views, tasks.sys_saved_view_scopes, tasks.sys_wakeups;
            DROP SEQUENCE tasks.sys_wakeups_lease_seq;
            RESET ROLE;
            SQL);
    }

    private function createWakeups(Connection $db, string $types): void
    {
        $db->unprepared(<<<SQL
            CREATE SEQUENCE tasks.sys_wakeups_lease_seq AS bigint START 1 CACHE 50;
            CREATE TABLE tasks.sys_wakeups (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                wakeup_type text NOT NULL CHECK (wakeup_type IN ({$types})),
                dedupe_key text NOT NULL CHECK (octet_length(dedupe_key) BETWEEN 1 AND 255 AND dedupe_key !~ '[[:cntrl:]]'),
                entity_type text NOT NULL CHECK (entity_type ~ '^[a-z][a-z0-9_.-]{0,127}$'),
                entity_id uuid NOT NULL,
                due_at timestamptz NOT NULL CHECK (isfinite(due_at)),
                available_at timestamptz NOT NULL CHECK (isfinite(available_at)),
                payload_json jsonb NOT NULL DEFAULT '{}' CHECK (jsonb_typeof(payload_json) = 'object'),
                status text NOT NULL DEFAULT 'pending'
                    CHECK (status IN ('pending', 'leased', 'done', 'cancelled', 'obsolete', 'dead_letter')),
                lease_owner text,
                lease_token bigint,
                lease_expires_at timestamptz,
                attempts int NOT NULL DEFAULT 0 CHECK (attempts >= 0),
                max_attempts int NOT NULL DEFAULT 10 CHECK (max_attempts BETWEEN 1 AND 100),
                last_error text,
                completed_at timestamptz,
                CHECK ((status = 'leased' AND lease_owner IS NOT NULL AND lease_token IS NOT NULL
                        AND lease_expires_at IS NOT NULL AND available_at = lease_expires_at)
                    OR (status <> 'leased' AND lease_owner IS NULL AND lease_token IS NULL AND lease_expires_at IS NULL))
            );
            CREATE UNIQUE INDEX uq_sys_wakeups_active ON tasks.sys_wakeups (company_id, wakeup_type, dedupe_key)
                WHERE status IN ('pending', 'leased');
            CREATE INDEX idx_sys_wakeups_claim ON tasks.sys_wakeups (wakeup_type, available_at, id)
                WHERE status IN ('pending', 'leased');
            CREATE INDEX idx_sys_wakeups_exhausted ON tasks.sys_wakeups (wakeup_type, available_at, id)
                WHERE status IN ('pending', 'leased') AND attempts >= max_attempts;
            REVOKE ALL ON tasks.sys_wakeups FROM PUBLIC;
            REVOKE INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER ON tasks.sys_wakeups FROM crm_core_worker;
            GRANT SELECT ON tasks.sys_wakeups TO crm_core_worker;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.sys_wakeups TO crm_core_runtime, crm_core_maintenance;
            GRANT SELECT, UPDATE ON tasks.sys_wakeups TO org_tree_reader;
            REVOKE ALL ON SEQUENCE tasks.sys_wakeups_lease_seq FROM PUBLIC, crm_core_worker, crm_core_runtime;
            GRANT USAGE, SELECT ON SEQUENCE tasks.sys_wakeups_lease_seq TO org_tree_reader;
            SQL);
        $visible = "company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])";
        $active = "company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        $this->policies($db, 'sys_wakeups', "$visible", "$active AND $visible", ', crm_core_worker');
        $db->unprepared(<<<'SQL'
            CREATE POLICY sys_wakeups_helper_select ON tasks.sys_wakeups FOR SELECT TO org_tree_reader USING (true);
            CREATE POLICY sys_wakeups_helper_update ON tasks.sys_wakeups FOR UPDATE TO org_tree_reader USING (true) WITH CHECK (true);
            SQL);
    }

    private function createViews(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE tasks.sys_saved_view_scopes (
                entity_code varchar(128) NOT NULL,
                scope_key varchar(1024) NOT NULL,
                CONSTRAINT sys_saved_view_scopes_pk PRIMARY KEY (entity_code, scope_key)
            );
            CREATE TABLE tasks.sys_saved_views (
                id uuid CONSTRAINT sys_saved_views_pk PRIMARY KEY,
                entity_code varchar(128) NOT NULL,
                workspace_id varchar(255),
                owner_kind varchar(64),
                owner_id varchar(255),
                scope_key varchar(1024) NOT NULL,
                kind varchar(64) NOT NULL,
                name jsonb NOT NULL,
                config jsonb NOT NULL,
                schema_version varchar(128) NOT NULL,
                revision bigint NOT NULL,
                is_default boolean NOT NULL,
                default_scope_key varchar(1024),
                position bigint NOT NULL,
                created_by varchar(128) NOT NULL,
                created_at timestamptz(6),
                updated_at timestamptz(6),
                CONSTRAINT sys_saved_views_default_scope_uq UNIQUE (entity_code, default_scope_key),
                CONSTRAINT sys_saved_views_scope_fk FOREIGN KEY (entity_code, scope_key)
                    REFERENCES tasks.sys_saved_view_scopes (entity_code, scope_key),
                CHECK (workspace_id IS NOT NULL AND split_part(scope_key, ':', 1) = workspace_id),
                CHECK (split_part(scope_key, ':', 2) = COALESCE(owner_id, '')),
                CHECK ((owner_id IS NULL AND owner_kind IS NULL) OR (owner_id IS NOT NULL AND owner_kind = 'user' AND owner_kind IS NOT NULL)),
                CHECK (default_scope_key IS NOT DISTINCT FROM (CASE WHEN is_default THEN scope_key END))
            );
            CREATE INDEX idx_sys_saved_views_scope ON tasks.sys_saved_views (entity_code, scope_key, position, id);
            REVOKE ALL ON tasks.sys_saved_view_scopes, tasks.sys_saved_views FROM PUBLIC, crm_core_worker;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.sys_saved_view_scopes, tasks.sys_saved_views
                TO crm_core_runtime, crm_core_maintenance;
            SQL);
        $company = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))";
        $companies = "((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::text[], ARRAY[]::text[]))::text[])";
        $actor = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), ''))";
        $shared = "((SELECT pg_catalog.current_setting('flexcrm.manage_shared_views', true)) = 'on')";
        $read = "workspace_id = $company AND workspace_id = ANY $companies AND (owner_id IS NULL OR owner_id = $actor)";
        $write = "($read) AND (owner_id = $actor OR (owner_id IS NULL AND $shared))";
        $this->policies($db, 'sys_saved_views', $read, $write);

        $workspace = "split_part(scope_key, ':', 1)";
        $owner = "NULLIF(split_part(scope_key, ':', 2), '')";
        $read = "$workspace = $company AND $workspace = ANY $companies AND ($owner IS NULL OR $owner = $actor)";
        $write = "($read) AND ($owner = $actor OR ($owner IS NULL AND $shared))";
        $this->policies($db, 'sys_saved_view_scopes', $read, $write);
    }

    private function policies(Connection $db, string $table, string $read, string $write, string $readers = ''): void
    {
        $db->unprepared(<<<SQL
            ALTER TABLE tasks.{$table} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.{$table} FORCE ROW LEVEL SECURITY;
            GRANT MAINTAIN ON TABLE tasks.{$table} TO crm_core_maintenance;
            CREATE POLICY {$table}_select ON tasks.{$table} FOR SELECT TO crm_core_runtime{$readers} USING ({$read});
            CREATE POLICY {$table}_insert ON tasks.{$table} FOR INSERT TO crm_core_runtime WITH CHECK ({$write});
            CREATE POLICY {$table}_update ON tasks.{$table} FOR UPDATE TO crm_core_runtime USING ({$write}) WITH CHECK ({$write});
            CREATE POLICY {$table}_delete ON tasks.{$table} FOR DELETE TO crm_core_runtime USING ({$write});
            CREATE POLICY {$table}_system ON tasks.{$table} AS PERMISSIVE FOR ALL TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
    }

    private function createHelpers(Connection $db, string $types): void
    {
        $db->unprepared(<<<SQL
            CREATE FUNCTION tasks.claim_wakeup_batch_v1(
                p_worker_id text, p_wakeup_types text[], p_per_type_limit int DEFAULT 20, p_lease_seconds int DEFAULT 60
            ) RETURNS SETOF tasks.sys_wakeups
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER SET search_path = pg_catalog, tasks, pg_temp
            AS \$function\$
            DECLARE
                v_limit int := least(greatest(coalesce(p_per_type_limit, 20), 1), 100);
                v_now timestamptz := clock_timestamp();
                v_until timestamptz;
            BEGIN
                IF p_worker_id IS NULL OR length(p_worker_id) NOT BETWEEN 1 AND 128
                    OR p_wakeup_types IS NULL OR cardinality(p_wakeup_types) > 36
                    OR NOT p_wakeup_types <@ ARRAY[{$types}]::text[] THEN
                    RAISE EXCEPTION 'invalid wakeup claim' USING ERRCODE = '22023';
                END IF;

                WITH expired AS MATERIALIZED (
                    SELECT picked.id FROM (SELECT DISTINCT unnest(p_wakeup_types) AS kind) AS t
                    CROSS JOIN LATERAL (
                        SELECT w.id FROM tasks.sys_wakeups w
                        WHERE w.wakeup_type = t.kind AND w.status IN ('pending', 'leased')
                            AND w.available_at <= v_now AND w.attempts >= w.max_attempts
                        ORDER BY w.available_at, w.id LIMIT v_limit FOR UPDATE SKIP LOCKED
                    ) AS picked
                )
                UPDATE tasks.sys_wakeups w SET status = 'dead_letter', completed_at = clock_timestamp(),
                    lease_owner = NULL, lease_token = NULL, lease_expires_at = NULL,
                    last_error = coalesce(w.last_error, 'lease_expired_max_attempts_exhausted')
                FROM expired WHERE w.id = expired.id;

                v_until := clock_timestamp() + make_interval(secs => least(greatest(coalesce(p_lease_seconds, 60), 5), 600));
                RETURN QUERY
                WITH candidates AS MATERIALIZED (
                    SELECT picked.id FROM (SELECT DISTINCT unnest(p_wakeup_types) AS kind) AS t
                    CROSS JOIN LATERAL (
                        SELECT w.id FROM tasks.sys_wakeups w
                        WHERE w.wakeup_type = t.kind AND w.status IN ('pending', 'leased')
                            AND w.available_at <= v_now AND w.attempts < w.max_attempts
                        ORDER BY w.available_at, w.id LIMIT v_limit FOR UPDATE SKIP LOCKED
                    ) AS picked
                )
                UPDATE tasks.sys_wakeups w SET status = 'leased', lease_owner = p_worker_id,
                    lease_token = nextval('tasks.sys_wakeups_lease_seq'), lease_expires_at = v_until,
                    available_at = v_until, attempts = w.attempts + 1
                FROM candidates WHERE w.id = candidates.id
                RETURNING w.*;
            END;
            \$function\$;
            SQL);
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION tasks.renew_wakeup_lease_v1(
                p_wakeup_id uuid, p_worker_id text, p_lease_token bigint, p_lease_seconds int DEFAULT 60
            ) RETURNS boolean
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER SET search_path = pg_catalog, tasks, pg_temp
            AS $function$
            DECLARE
                v_until timestamptz := clock_timestamp() + make_interval(secs => least(greatest(coalesce(p_lease_seconds, 60), 5), 600));
            BEGIN
                UPDATE tasks.sys_wakeups SET lease_expires_at = greatest(lease_expires_at, v_until),
                    available_at = greatest(lease_expires_at, v_until)
                WHERE id = p_wakeup_id AND status = 'leased' AND lease_owner = p_worker_id
                    AND lease_token = p_lease_token AND lease_expires_at > clock_timestamp();
                RETURN FOUND;
            END;
            $function$;

            CREATE FUNCTION tasks.complete_wakeup_v1(
                p_wakeup_id uuid, p_worker_id text, p_lease_token bigint, p_outcome text,
                p_next_available_at timestamptz DEFAULT NULL, p_last_error text DEFAULT NULL
            ) RETURNS boolean
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER SET search_path = pg_catalog, tasks, pg_temp
            AS $function$
            BEGIN
                IF p_outcome IS NULL OR p_outcome NOT IN ('done', 'retry', 'obsolete', 'dead_letter') THEN
                    RAISE EXCEPTION 'invalid wakeup outcome' USING ERRCODE = '22023';
                END IF;
                UPDATE tasks.sys_wakeups w SET
                    status = CASE WHEN p_outcome <> 'retry' THEN p_outcome
                        WHEN attempts >= max_attempts THEN 'dead_letter' ELSE 'pending' END,
                    available_at = CASE WHEN p_outcome = 'retry' AND attempts < max_attempts
                        THEN coalesce(p_next_available_at, clock_timestamp()) ELSE available_at END,
                    completed_at = CASE WHEN p_outcome <> 'retry' OR attempts >= max_attempts THEN clock_timestamp() END,
                    last_error = left(p_last_error, 1024),
                    lease_owner = NULL, lease_token = NULL, lease_expires_at = NULL
                WHERE w.id = p_wakeup_id AND w.status = 'leased' AND w.lease_owner = p_worker_id
                    AND w.lease_token = p_lease_token AND w.lease_expires_at > clock_timestamp()
                    AND w.company_id = (SELECT nullif(current_setting('flexcrm.company_id', true), '')::uuid)
                    AND EXISTS (
                        SELECT 1 FROM tasks.sys_wakeups fence
                        WHERE fence.id = p_wakeup_id AND fence.status = 'leased' AND fence.lease_owner = p_worker_id
                            AND fence.lease_token = p_lease_token AND fence.lease_expires_at > clock_timestamp()
                    );
                RETURN FOUND;
            END;
            $function$;
            SQL);
    }
};
