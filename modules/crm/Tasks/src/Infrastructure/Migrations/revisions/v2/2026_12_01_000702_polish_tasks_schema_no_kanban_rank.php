<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    private const array COMPANY_SCOPED_TABLES = [
        'tsk_task_types',
        'tsk_projects',
        'tsk_stages',
        'tsk_sprints',
        'tsk_tasks',
        'tsk_task_targets',
        'tsk_task_coassignees',
        'tsk_task_watchers',
        'tsk_checklist_items',
        'tsk_timers',
        'tsk_time_logs',
        'tsk_user_performance_daily',
        'tsk_dependencies',
        'tsk_templates',
        'tsk_template_children',
        'tsk_recurrence_rules',
        'tsk_spawn_receipts',
    ];

    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'contract';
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

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            ALTER TABLE IF EXISTS tasks.tasks DROP COLUMN IF EXISTS kanban_rank;

            ALTER TABLE tasks.tasks
                ADD COLUMN IF NOT EXISTS estimated_seconds integer NOT NULL DEFAULT 0 CHECK (estimated_seconds >= 0),
                ADD COLUMN IF NOT EXISTS logged_seconds integer NOT NULL DEFAULT 0 CHECK (logged_seconds >= 0),
                ADD COLUMN IF NOT EXISTS updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp();

            ALTER TABLE tasks.checklist_items
                ADD COLUMN IF NOT EXISTS is_mandatory boolean NOT NULL DEFAULT true;

            ALTER TABLE tasks.dependencies
                ADD COLUMN IF NOT EXISTS lag_work_minutes integer NOT NULL DEFAULT 0;

            ALTER TABLE tasks.templates
                ADD COLUMN IF NOT EXISTS role_bindings_json jsonb NOT NULL DEFAULT '{}'::jsonb,
                ADD COLUMN IF NOT EXISTS dag_edges_json jsonb NOT NULL DEFAULT '[]'::jsonb,
                ADD COLUMN IF NOT EXISTS recurrence_rrule text NULL;

            CREATE TABLE IF NOT EXISTS tasks.spawn_receipts (
                company_id uuid NOT NULL,
                event_id uuid NOT NULL,
                spawned_task_ids jsonb NOT NULL DEFAULT '[]'::jsonb,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, event_id)
            );

            GRANT UPDATE (assignee_id, status, completed_at, estimated_seconds, logged_seconds, updated_at)
                ON tasks.tasks TO crm_core_runtime;

            CREATE OR REPLACE FUNCTION tasks.guard_task_status() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, tasks, pg_temp AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND NEW.status IS NOT DISTINCT FROM OLD.status THEN
                    RETURN NEW;
                END IF;
                IF (TG_OP = 'INSERT' AND NEW.status <> 'open')
                    OR (
                        TG_OP = 'UPDATE'
                        AND current_user <> 'crm_core_owner'
                        AND COALESCE(pg_catalog.current_setting('flexcrm.fsm_guard_token', true), '') !~ '\A[0-9a-f]{32}\z'
                    ) THEN
                    RAISE EXCEPTION 'tsk_state_machine_required' USING ERRCODE = '42501';
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL);

        foreach (self::COMPANY_SCOPED_TABLES as $legacyName) {
            $table = substr($legacyName, 4);
            foreach (['select', 'insert', 'update', 'delete', 'system', 'system_select', 'system_insert', 'system_update', 'system_delete'] as $suffix) {
                $db->statement(sprintf('DROP POLICY IF EXISTS "p_%s_%s" ON "tasks"."%s"', $legacyName, $suffix, $table));
                $db->statement(sprintf('DROP POLICY IF EXISTS "%s_%s" ON "tasks"."%s"', $legacyName, $suffix, $table));
            }
            $db->statement(sprintf('DROP POLICY IF EXISTS "%s_maint" ON "tasks"."%s"', $legacyName, $table));

            $builder = $rls->forTable($table)
                ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
                ->withMaintenanceRole('crm_core_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->companyScoped(
                    scopeColumn: 'company_id',
                    activeScopeGuc: 'flexcrm.active_company_id',
                    visibleScopesGuc: 'flexcrm.visible_company_ids',
                    modeGuc: 'flexcrm.company_mode',
                    activeScopeFallbackGuc: 'flexcrm.company_id',
                );

            if ($table === 'tasks') {
                // Preserve column-level UPDATE protection while permitting guarded StateMachine transitions
                foreach ($builder->buildTableStatements() as $stmt) {
                    if (str_starts_with($stmt, 'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE "tasks"."tasks" TO')) {
                        continue;
                    }
                    $db->statement($stmt);
                }
                $db->statement('GRANT SELECT, INSERT, DELETE ON TABLE "tasks"."tasks" TO "crm_core_runtime"');
                $db->statement('GRANT UPDATE (project_id, stage_id, sprint_id, parent_task_id, task_type_id, proc_instance_id, recurrence_rule_id, occurrence_key, recurrence_detached, title, description, status, priority, requires_acceptance, assignee_id, department_id, custom_data, planned_start_at, due_at, completed_at, estimated_minutes, estimated_seconds, logged_seconds, needs_reassignment, version, event_sequence, updated_at, deleted_at) ON TABLE "tasks"."tasks" TO "crm_core_runtime"');
                $db->statement('GRANT SELECT ON TABLE "tasks"."tasks" TO "crm_core_worker"');
                $db->statement('GRANT UPDATE (overdue_at, event_sequence) ON TABLE "tasks"."tasks" TO "crm_core_worker"');
                $db->statement('GRANT INSERT (company_id, project_id, task_type_id, recurrence_rule_id, occurrence_key, title, description, author_id, assignee_id, planned_start_at, due_at, requires_acceptance) ON TABLE "tasks"."tasks" TO "crm_core_worker"');
            } else {
                $builder->applyToTable();
            }
        }

        // SELECT * in an existing view retains the column list from its creation.
        // Refresh the public N−1 names only after the base columns and grants exist.
        foreach (['tasks', 'checklist_items', 'dependencies', 'templates', 'spawn_receipts'] as $name) {
            $db->statement("CREATE OR REPLACE VIEW tasks.tsk_{$name} WITH (security_invoker = true) AS SELECT * FROM tasks.{$name}");
        }
        $db->unprepared(<<<'SQL'
            GRANT UPDATE (estimated_seconds, logged_seconds, updated_at) ON tasks.tsk_tasks TO crm_core_runtime;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_spawn_receipts TO crm_core_runtime, crm_core_worker;
            GRANT SELECT ON tasks.spawn_receipts, tasks.tsk_spawn_receipts TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // The contract removed kanban_rank and may have reused pre-existing columns.
        throw new LogicException('Restore the pre-contract backup to reverse the tasks schema contract.');
    }
};
