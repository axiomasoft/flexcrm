<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

$directory = dirname(__DIR__, 4).'/modules/crm/DynamicProcesses/src/Infrastructure/Persistence/Migrations/';
$statements = array_map(static fn (string $file): string =>
    file_get_contents($directory.$file) ?: throw new RuntimeException('Missing Strategy C migration SQL.'),
    ['smart-process-tables.sql', 'projection-tables.sql', 'projection-triggers.sql', 'smart-process-quota.sql'],
);

return new class($statements) extends FlexTenantMigration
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
    private const array TABLES = [
        'proc_field_schemas', 'proc_field_defs', 'proc_custom_entities', 'proc_entity_stages', 'proc_records',
        'proc_idx_text', 'proc_idx_num', 'proc_idx_ts', 'proc_idx_uuid',
    ];

    public function __construct(private readonly array $statements) {}


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = DB::connection($this->getConnection());
        if (!$db->pretending() && ($db->transactionLevel() === 0 || $db->scalar(<<<'SQL'
            SELECT pg_catalog.current_database() = ?
                AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
                AND pg_catalog.to_regclass('public.tenant_binding') IS NOT NULL
            SQL, [$db->getDatabaseName()], false) !== true)) {
            throw new RuntimeException('Strategy C requires a PostgreSQL 19 tenant migration transaction.');
        }
        $db->unprepared("SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '60s'; SET LOCAL ROLE crm_core_owner");
        foreach ($this->statements as $sql) {
            $db->unprepared($sql);
        }

        $visible = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting(
                'flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            SQL;
        $active = "$visible AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        foreach (self::TABLES as $table) {
            $db->unprepared(<<<SQL
                ALTER TABLE tasks.{$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE tasks.{$table} FORCE ROW LEVEL SECURITY;
                REVOKE ALL ON tasks.{$table} FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
                GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.{$table} TO crm_core_runtime, crm_core_maintenance, crm_core_migrator;
                GRANT MAINTAIN ON TABLE tasks.{$table} TO crm_core_maintenance;
                GRANT SELECT ON tasks.{$table} TO crm_core_worker, flexcrm_archiver, flexcrm_replicator;
                CREATE POLICY p_{$table}_select ON tasks.{$table} FOR SELECT TO crm_core_runtime, crm_core_worker USING ({$visible});
                CREATE POLICY p_{$table}_insert ON tasks.{$table} FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK ({$active});
                CREATE POLICY p_{$table}_update ON tasks.{$table} FOR UPDATE TO crm_core_runtime, crm_core_worker USING ({$active}) WITH CHECK ({$active});
                CREATE POLICY p_{$table}_delete ON tasks.{$table} FOR DELETE TO crm_core_runtime, crm_core_worker USING ({$active});
                CREATE POLICY p_{$table}_system ON tasks.{$table} AS PERMISSIVE FOR ALL TO crm_core_maintenance
                    USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
                SQL);
        }
        $db->unprepared(<<<SQL
            REVOKE UPDATE ON tasks.proc_records FROM crm_core_runtime;
            GRANT UPDATE (title, owner_id, department_id, data, active_proc_inst_id, is_locked, version, archived_at)
                ON tasks.proc_records TO crm_core_runtime;
            CREATE POLICY p_proc_records_transition_select ON tasks.proc_records FOR SELECT TO crm_core_owner USING ({$active});
            CREATE POLICY p_proc_records_transition_update ON tasks.proc_records FOR UPDATE TO crm_core_owner
                USING ({$active}) WITH CHECK ({$active});
            CREATE POLICY p_proc_entities_transition_select ON tasks.proc_custom_entities FOR SELECT TO crm_core_owner USING ({$active});
            CREATE POLICY p_proc_stages_transition_select ON tasks.proc_entity_stages FOR SELECT TO crm_core_owner USING ({$active});
            CREATE POLICY p_proc_fields_transition_select ON tasks.proc_field_defs FOR SELECT TO crm_core_owner USING ({$active});
            GRANT SELECT (field_schema_id) ON tasks.tsk_task_types TO crm_core_worker;
            GRANT UPDATE (index_state) ON tasks.proc_field_defs TO crm_core_worker;
            GRANT INSERT, UPDATE, DELETE ON tasks.proc_idx_text, tasks.proc_idx_num, tasks.proc_idx_ts, tasks.proc_idx_uuid TO crm_core_worker;
            CREATE POLICY p_sys_wakeups_projection_insert ON tasks.sys_wakeups FOR INSERT TO crm_core_worker
              WITH CHECK ({$active} AND wakeup_type = 'proc.idx_backfill' AND entity_type = 'proc.field');
            ALTER VIEW tasks.proc_entity_records SET (security_invoker = true);
            RESET ROLE;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = DB::connection($this->getConnection());
        $db->unprepared(<<<'SQL'
            SET LOCAL ROLE crm_core_owner;
            REVOKE SELECT (field_schema_id) ON tasks.tsk_task_types FROM crm_core_worker;
            DROP POLICY p_sys_wakeups_projection_insert ON tasks.sys_wakeups;
            DROP FUNCTION access.consume_entity_quota_v1(integer, numeric);
            DROP TRIGGER trg_tsk_tasks_purge_proc_idx ON tasks.tsk_tasks;
            DROP TRIGGER trg_tsk_tasks_sync_proc_idx ON tasks.tsk_tasks;
            DROP VIEW tasks.proc_entity_records;
            DROP TRIGGER trg_proc_records_sync_proc_idx ON tasks.proc_records;
            DROP TRIGGER trg_proc_records_purge_proc_idx ON tasks.proc_records;
            DROP TRIGGER trg_proc_records_guard_stage ON tasks.proc_records;
            DROP FUNCTION tasks.proc_transition_record(uuid, uuid, uuid, uuid, integer, uuid);
            DROP FUNCTION tasks.proc_purge_projections(), tasks.proc_sync_task_projections(), tasks.proc_sync_record_projections(), tasks.proc_guard_stage();
            DROP FUNCTION tasks.proc_project_field(text, uuid, uuid, tasks.proc_field_defs, jsonb);
            DROP FUNCTION tasks.proc_clear_projections(uuid, text, uuid, uuid);
            DROP FUNCTION tasks.proc_lock_field_schema(uuid, boolean);
            SQL);
        foreach (array_reverse(self::TABLES) as $table) {
            $db->unprepared("DROP TABLE tasks.{$table}");
        }
        $db->unprepared('RESET ROLE');
    }
};
