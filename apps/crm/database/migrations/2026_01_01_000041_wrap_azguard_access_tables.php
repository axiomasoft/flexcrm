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


    private const array TABLES = [
        'azg_storage_state', 'azg_panel_state', 'azg_subject_revisions', 'azg_permissions',
        'azg_role_grants', 'azg_permission_grants', 'azg_audit_log',
    ];

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = DB::connection($this->getConnection());
        $initialRole = $this->assertTarget($db);
        $db->unprepared("SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '60s'; SET LOCAL ROLE crm_core_owner;");
        $this->createStorage($db);
        $this->installPolicies($db);
        $this->installQuotaPolicies($db);
        $db->selectOne("SELECT pg_catalog.set_config('role', ?, true)", [$initialRole], false);
    }

    private function assertTarget(Connection $db): string
    {
        $expectedBinding = $db->getConfig('tenant_binding');
        $target = $db->selectOne(<<<'SQL'
            SELECT pg_catalog.current_setting('role') AS role_name,
                   pg_catalog.has_table_privilege(current_user, c.oid, 'SELECT') AS binding_readable
            FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relname = 'tenant_binding' AND c.relkind = 'r'
              AND pg_catalog.current_database() = ? AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
            SQL, [$db->getDatabaseName()], false);
        if ($db->transactionLevel() === 0 || $target === null) {
            throw new RuntimeException('AzGuard storage installation requires a transaction on the configured PostgreSQL 19 tenant database.');
        }
        if (($expectedBinding !== null || $target->binding_readable) && $db->scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT FROM public.tenant_binding AS b WHERE b.singleton
                  AND b.owner_id = 'tenant-postgres' AND b.protocol IN ('tenant.binding/1', 'tenant-postgres/v1')
                  AND b.resource_ref <> '' AND b.incarnation <> '' AND b.recovery_generation <> ''
                  AND pg_catalog.to_jsonb(b) @> ?::jsonb
            )
            SQL, [json_encode($expectedBinding ?? (object) [], JSON_THROW_ON_ERROR)], false) !== true) {
            throw new RuntimeException('The AzGuard storage migration tenant binding did not match.');
        }

        return $target->role_name;
    }

    private function createStorage(Connection $db): void
    {
        // Layout from AzGuard 2.0 StorageSchema and AuditSchema for the default UUID storage.
        // The central template builder can apply this host DDL without booting an AzGuard panel.
        $db->unprepared(<<<'SQL'
            CREATE TABLE access.azg_storage_state (
                id smallint CONSTRAINT azg_ss_pk PRIMARY KEY CONSTRAINT azg_ss_singleton CHECK (id = 1),
                schema json NOT NULL
            );
            INSERT INTO access.azg_storage_state (id, schema)
            VALUES (1, '{"version":2,"identity_codec":1,"storage_id":"default","prefix":"azg_","host_keys":"uuid"}');

            CREATE TABLE access.azg_panel_state (
                panel varchar(64) COLLATE "C" CONSTRAINT azg_ps_pk PRIMARY KEY,
                version bigint NOT NULL DEFAULT 0, incarnation varchar(26) COLLATE "C" NOT NULL,
                updated_at timestamp(0) without time zone NOT NULL, epoch bigint NOT NULL DEFAULT 0
            );
            CREATE TABLE access.azg_subject_revisions (
                panel varchar(64) COLLATE "C" NOT NULL,
                subject_type varchar(128) COLLATE "C" NOT NULL, subject_id uuid NOT NULL,
                revision bigint NOT NULL DEFAULT 0, CONSTRAINT azg_sr_pk PRIMARY KEY (panel, subject_type, subject_id)
            );
            CREATE TABLE access.azg_permissions (
                id bigserial PRIMARY KEY, panel varchar(64) COLLATE "C" NOT NULL,
                tenant_key varchar(200) COLLATE "C" NOT NULL, tenant_type varchar(128) COLLATE "C", tenant_id uuid,
                name varchar(255) COLLATE "C" NOT NULL, label varchar(191), "group" varchar(191), description text,
                meta json, created_at timestamp(0) without time zone, updated_at timestamp(0) without time zone,
                CONSTRAINT azg_pm_identity UNIQUE (panel, tenant_key, name),
                CONSTRAINT azg_pm_tenant_pair CHECK (
                    ((tenant_key = 'global') = (tenant_type IS NULL AND tenant_id IS NULL))
                    AND ((tenant_type IS NULL) = (tenant_id IS NULL))
                )
            );
            CREATE TABLE access.azg_audit_log (
                id bigserial PRIMARY KEY, event_id varchar(26) COLLATE "C" NOT NULL,
                type varchar(64) COLLATE "C" NOT NULL, panel varchar(64) COLLATE "C" NOT NULL,
                tenant_key varchar(200) COLLATE "C" NOT NULL, tenant_type varchar(128) COLLATE "C", tenant_id uuid,
                subject_type varchar(128) COLLATE "C", subject_id uuid,
                actor_type varchar(128) COLLATE "C", actor_id uuid, actor_reason text,
                correlation_id varchar(26) COLLATE "C" NOT NULL,
                payload json NOT NULL, occurred_at timestamp(0) without time zone NOT NULL,
                CONSTRAINT azg_al_event UNIQUE (event_id),
                CONSTRAINT azg_al_tenant_pair CHECK (
                    ((tenant_key = 'global') = (tenant_type IS NULL AND tenant_id IS NULL))
                    AND ((tenant_type IS NULL) = (tenant_id IS NULL))
                )
            );
            CREATE INDEX azg_al_time ON access.azg_audit_log (panel, occurred_at);
            CREATE INDEX azg_al_subject ON access.azg_audit_log (panel, tenant_key, subject_type, subject_id);
            CREATE INDEX azg_al_corr ON access.azg_audit_log (correlation_id);
            SQL);
        foreach (['role' => ['rg', 64], 'permission' => ['pg', 255]] as $identity => [$suffix, $length]) {
            $table = "access.azg_{$identity}_grants";
            $db->unprepared(<<<SQL
                CREATE TABLE {$table} (
                    id bigserial PRIMARY KEY, panel varchar(64) COLLATE "C" NOT NULL,
                    tenant_key varchar(200) COLLATE "C" NOT NULL, tenant_type varchar(128) COLLATE "C", tenant_id uuid,
                    {$identity} varchar({$length}) COLLATE "C" NOT NULL,
                    subject_type varchar(128) COLLATE "C" NOT NULL, subject_id uuid NOT NULL,
                    context_key varchar(200) COLLATE "C" NOT NULL, context_type varchar(128) COLLATE "C", context_id uuid,
                    origin varchar(128) COLLATE "C" NOT NULL DEFAULT 'manual', expires_at timestamp(0) without time zone,
                    actor_type varchar(128) COLLATE "C", actor_id uuid, actor_reason text,
                    meta json, created_at timestamp(0) without time zone, updated_at timestamp(0) without time zone,
                    CONSTRAINT azg_{$suffix}_identity UNIQUE (panel, tenant_key, {$identity}, subject_type, subject_id, context_key, origin),
                    CONSTRAINT azg_{$suffix}_tenant_pair CHECK (
                        ((tenant_key = 'global') = (tenant_type IS NULL AND tenant_id IS NULL))
                        AND ((tenant_type IS NULL) = (tenant_id IS NULL))
                    ),
                    CONSTRAINT azg_{$suffix}_context_pair CHECK (
                        ((context_key = 'global') = (context_type IS NULL AND context_id IS NULL))
                        AND ((context_type IS NULL) = (context_id IS NULL))
                    )
                );
                CREATE INDEX azg_{$suffix}_subject ON {$table} (panel, tenant_key, subject_type, subject_id, context_key);
                CREATE INDEX azg_{$suffix}_context ON {$table} (panel, tenant_key, context_type, context_id);
                CREATE INDEX azg_{$suffix}_origin ON {$table} (panel, tenant_key, origin);
                CREATE INDEX azg_{$suffix}_expiry ON {$table} (expires_at);
                SQL);
        }
    }

    private function installPolicies(Connection $db): void
    {
        $account = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
        $system = "(SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
        $roles = 'crm_core_runtime, crm_core_worker, crm_core_owner';
        foreach (self::TABLES as $table) {
            $db->unprepared(<<<SQL
                ALTER TABLE access.{$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE access.{$table} FORCE ROW LEVEL SECURITY;
                REVOKE ALL ON access.{$table} FROM PUBLIC;
                GRANT SELECT, INSERT, UPDATE, DELETE ON access.{$table}
                    TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
                GRANT MAINTAIN ON TABLE access.{$table} TO crm_core_maintenance;
                GRANT SELECT ON access.{$table} TO flexcrm_archiver, flexcrm_replicator;
                CREATE POLICY p_{$table}_select ON access.{$table} FOR SELECT TO {$roles} USING ({$account});
                CREATE POLICY p_{$table}_insert ON access.{$table} FOR INSERT TO {$roles} WITH CHECK ({$account});
                CREATE POLICY p_{$table}_update ON access.{$table} FOR UPDATE TO {$roles} USING ({$account}) WITH CHECK ({$account});
                CREATE POLICY p_{$table}_delete ON access.{$table} FOR DELETE TO {$roles} USING ({$account});
                CREATE POLICY p_{$table}_system ON access.{$table} AS PERMISSIVE FOR ALL TO crm_core_maintenance
                    USING ({$system}) WITH CHECK ({$system});
                SQL);
        }
        $db->unprepared(<<<'SQL'
            GRANT USAGE, SELECT ON SEQUENCE access.azg_permissions_id_seq, access.azg_role_grants_id_seq,
                access.azg_permission_grants_id_seq, access.azg_audit_log_id_seq
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT ON SEQUENCE access.azg_permissions_id_seq, access.azg_role_grants_id_seq,
                access.azg_permission_grants_id_seq, access.azg_audit_log_id_seq TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    private function installQuotaPolicies(Connection $db): void
    {
        // Attach Template A to the P3.3 counter without resetting counters or permitting runtime DML.
        $account = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
        $visible = "company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])";
        $active = "{$account} AND {$visible} AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        $db->unprepared(<<<SQL
            GRANT SELECT ON access.acc_quota_counters TO crm_core_runtime, crm_core_worker, flexcrm_archiver, flexcrm_replicator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON access.acc_quota_counters TO crm_core_maintenance, crm_core_migrator;
            GRANT MAINTAIN ON TABLE access.acc_quota_counters TO crm_core_maintenance;
            ALTER POLICY quota_counter_select ON access.acc_quota_counters
                TO crm_core_runtime, crm_core_worker, crm_core_owner, org_tree_reader USING ({$account} AND {$visible});
            ALTER POLICY quota_counter_insert ON access.acc_quota_counters WITH CHECK ({$active});
            ALTER POLICY quota_counter_update ON access.acc_quota_counters USING ({$active}) WITH CHECK ({$active});
            ALTER POLICY quota_counter_delete ON access.acc_quota_counters USING ({$active});
            CREATE POLICY p_acc_quota_counters_system ON access.acc_quota_counters AS PERMISSIVE FOR ALL TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = DB::connection($this->getConnection());
        $company = "company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        $db->unprepared(<<<SQL
            DROP POLICY p_acc_quota_counters_system ON access.acc_quota_counters;
            ALTER POLICY quota_counter_select ON access.acc_quota_counters TO crm_core_owner, org_tree_reader USING ({$company});
            ALTER POLICY quota_counter_insert ON access.acc_quota_counters WITH CHECK ({$company});
            ALTER POLICY quota_counter_update ON access.acc_quota_counters USING ({$company}) WITH CHECK ({$company});
            ALTER POLICY quota_counter_delete ON access.acc_quota_counters USING ({$company});
            REVOKE SELECT ON access.acc_quota_counters FROM crm_core_runtime, crm_core_worker;
            REVOKE SELECT, INSERT, UPDATE, DELETE ON access.acc_quota_counters FROM crm_core_maintenance;
            SQL);
        foreach (array_reverse(self::TABLES) as $table) {
            $db->statement("DROP TABLE access.{$table}");
        }
    }
};
