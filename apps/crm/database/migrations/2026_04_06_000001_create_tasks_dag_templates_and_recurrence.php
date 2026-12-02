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
        return 'tasks';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    private const array TABLES = ['tsk_dependencies', 'tsk_templates', 'tsk_template_children', 'tsk_recurrence_rules'];


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = DB::connection($this->getConnection());
        $db->unprepared("SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '60s'; SET LOCAL ROLE crm_core_owner");
        $this->createTables($db);
        foreach (self::TABLES as $table) {
            $this->applyRls($db, $table);
        }
        $this->grantRecurrenceWorker($db);
        $db->unprepared('RESET ROLE');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = DB::connection($this->getConnection());
        $db->unprepared(<<<'SQL'
            SET LOCAL ROLE crm_core_owner;
            REVOKE SELECT (company_id, id, requires_acceptance) ON tasks.tsk_task_types FROM crm_core_worker;
            DROP POLICY p_sys_wakeups_recurrence_worker_insert ON tasks.sys_wakeups;
            DROP POLICY p_tsk_tasks_recurrence_worker_insert ON tasks.tsk_tasks;
            REVOKE INSERT (company_id, wakeup_type, dedupe_key, entity_type, entity_id, due_at, available_at, payload_json)
                ON tasks.sys_wakeups FROM crm_core_worker;
            REVOKE INSERT (company_id, project_id, task_type_id, recurrence_rule_id, occurrence_key, title,
                description, author_id, assignee_id, planned_start_at, due_at, requires_acceptance)
                ON tasks.tsk_tasks FROM crm_core_worker;
            ALTER TABLE tasks.tsk_tasks DROP CONSTRAINT tsk_tasks_recurrence_rule_fk;
            DROP TABLE tasks.tsk_dependencies, tasks.tsk_recurrence_rules, tasks.tsk_template_children, tasks.tsk_templates;
            ALTER TABLE tasks.tsk_tasks DROP CONSTRAINT tsk_tasks_company_project_id_key;
            RESET ROLE;
            SQL);
    }

    private function createTables(Connection $db): void
    {
        // P4.5 already owns the recurrence task columns and their partial unique index.
        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_tasks ADD CONSTRAINT tsk_tasks_company_project_id_key UNIQUE (company_id, project_id, id);
            CREATE TABLE tasks.tsk_dependencies (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                project_id uuid NOT NULL,
                predecessor_task_id uuid NOT NULL,
                successor_task_id uuid NOT NULL,
                dependency_type varchar(2) NOT NULL CHECK (dependency_type IN ('FS', 'SS', 'FF', 'SF')),
                lag_minutes integer NOT NULL DEFAULT 0,
                CHECK (predecessor_task_id <> successor_task_id),
                UNIQUE (company_id, predecessor_task_id, successor_task_id),
                FOREIGN KEY (company_id, project_id) REFERENCES tasks.tsk_projects (company_id, id) ON DELETE CASCADE,
                FOREIGN KEY (company_id, project_id, predecessor_task_id)
                    REFERENCES tasks.tsk_tasks (company_id, project_id, id) ON DELETE CASCADE,
                FOREIGN KEY (company_id, project_id, successor_task_id)
                    REFERENCES tasks.tsk_tasks (company_id, project_id, id) ON DELETE CASCADE
            );
            CREATE INDEX tsk_dependencies_project_walk_idx ON tasks.tsk_dependencies (company_id, project_id, predecessor_task_id);
            CREATE INDEX tsk_dependencies_successor_idx ON tasks.tsk_dependencies (company_id, project_id, successor_task_id);

            CREATE TABLE tasks.tsk_templates (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                title varchar(255) NOT NULL CHECK (btrim(title) <> ''),
                author_id uuid NOT NULL,
                archived_at timestamptz,
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                UNIQUE (company_id, id)
            );
            CREATE INDEX tsk_templates_active_idx ON tasks.tsk_templates (company_id, id) WHERE archived_at IS NULL;

            CREATE TABLE tasks.tsk_template_children (
                company_id uuid NOT NULL,
                template_id uuid NOT NULL,
                node_key varchar(64) NOT NULL,
                parent_node_key varchar(64),
                title varchar(255) NOT NULL CHECK (btrim(title) <> ''),
                relative_start_offset_min integer NOT NULL DEFAULT 0,
                relative_due_offset_min integer NOT NULL DEFAULT 0,
                calendar_mode text NOT NULL CHECK (calendar_mode IN ('business', 'calendar')),
                intra_dependencies_json jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(intra_dependencies_json) = 'array'),
                PRIMARY KEY (template_id, node_key),
                UNIQUE (company_id, template_id, node_key),
                FOREIGN KEY (company_id, template_id) REFERENCES tasks.tsk_templates (company_id, id) ON DELETE CASCADE,
                FOREIGN KEY (company_id, template_id, parent_node_key)
                    REFERENCES tasks.tsk_template_children (company_id, template_id, node_key),
                CHECK (parent_node_key IS DISTINCT FROM node_key),
                CHECK (relative_due_offset_min >= relative_start_offset_min)
            );

            CREATE TABLE tasks.tsk_recurrence_rules (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                project_id uuid,
                task_type_id uuid,
                template_id uuid,
                author_id uuid NOT NULL,
                title varchar(255) NOT NULL CHECK (btrim(title) <> ''),
                description text,
                rfc5545_rrule text NOT NULL CHECK (
                    length(rfc5545_rrule) BETWEEN 1 AND 2048 AND upper(rfc5545_rrule) !~ 'Z|TZID'
                ),
                tz_name text NOT NULL,
                wall_time time NOT NULL CHECK (wall_time < TIME '24:00'),
                anchor_local_date date NOT NULL,
                until_local_date date CHECK (until_local_date >= anchor_local_date),
                materialized_until date,
                catchup_policy text NOT NULL CHECK (catchup_policy IN ('skip_missed', 'create_latest')),
                status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'paused', 'archived')),
                rule_version integer NOT NULL DEFAULT 1 CHECK (rule_version > 0),
                window_days integer NOT NULL DEFAULT 30 CHECK (window_days BETWEEN 1 AND 30),
                UNIQUE (company_id, id),
                FOREIGN KEY (company_id, project_id) REFERENCES tasks.tsk_projects (company_id, id),
                FOREIGN KEY (company_id, task_type_id) REFERENCES tasks.tsk_task_types (company_id, id),
                FOREIGN KEY (company_id, template_id) REFERENCES tasks.tsk_templates (company_id, id)
            );
            CREATE INDEX tsk_recurrence_rules_project_idx ON tasks.tsk_recurrence_rules (company_id, project_id);
            ALTER TABLE tasks.tsk_tasks
                ADD CONSTRAINT tsk_tasks_recurrence_rule_fk FOREIGN KEY (company_id, recurrence_rule_id)
                    REFERENCES tasks.tsk_recurrence_rules (company_id, id) NOT VALID;
            SQL);
    }

    private function applyRls(Connection $db, string $table): void
    {
        $visible = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            SQL;
        $active = "$visible AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        $db->unprepared(<<<SQL
            ALTER TABLE tasks.{$table} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.{$table} FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.{$table} FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.{$table} TO crm_core_runtime, crm_core_maintenance, crm_core_migrator;
            GRANT MAINTAIN ON TABLE tasks.{$table} TO crm_core_maintenance;
            GRANT SELECT ON tasks.{$table} TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY p_{$table}_select ON tasks.{$table} FOR SELECT TO crm_core_runtime, crm_core_worker USING ({$visible});
            CREATE POLICY p_{$table}_insert ON tasks.{$table} FOR INSERT TO crm_core_runtime WITH CHECK ({$active});
            CREATE POLICY p_{$table}_update ON tasks.{$table} FOR UPDATE TO crm_core_runtime, crm_core_worker USING ({$active}) WITH CHECK ({$active});
            CREATE POLICY p_{$table}_delete ON tasks.{$table} FOR DELETE TO crm_core_runtime USING ({$active});
            CREATE POLICY p_{$table}_system ON tasks.{$table} AS PERMISSIVE FOR ALL TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
    }

    private function grantRecurrenceWorker(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            GRANT SELECT, UPDATE (materialized_until) ON tasks.tsk_recurrence_rules TO crm_core_worker;
            GRANT SELECT (company_id, id, requires_acceptance) ON tasks.tsk_task_types TO crm_core_worker;
            GRANT INSERT (company_id, project_id, task_type_id, recurrence_rule_id, occurrence_key, title,
                description, author_id, assignee_id, planned_start_at, due_at, requires_acceptance)
                ON tasks.tsk_tasks TO crm_core_worker;
            CREATE POLICY p_tsk_tasks_recurrence_worker_insert ON tasks.tsk_tasks AS RESTRICTIVE
                FOR INSERT TO crm_core_worker WITH CHECK (recurrence_rule_id IS NOT NULL AND occurrence_key IS NOT NULL);
            GRANT INSERT (company_id, wakeup_type, dedupe_key, entity_type, entity_id, due_at, available_at, payload_json)
                ON tasks.sys_wakeups TO crm_core_worker;
            CREATE POLICY p_sys_wakeups_recurrence_worker_insert ON tasks.sys_wakeups FOR INSERT TO crm_core_worker WITH CHECK (
                wakeup_type = 'tsk.recurrence_materialize' AND entity_type = 'tsk.recurrence_rule'
                AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            );
            SQL);
    }
};
