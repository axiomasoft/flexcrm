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

    private const array TABLES = [
        'proc_templates', 'proc_definitions', 'proc_versions', 'proc_drafts', 'proc_instances',
        'proc_tokens', 'proc_steps', 'proc_approval_steps', 'proc_approval_assignments', 'proc_incidents',
    ];


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = DB::connection($this->getConnection());
        $db->unprepared("SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '60s'; SET LOCAL ROLE crm_core_owner");
        $this->createDefinitions($db);
        $this->createRuntime($db);
        $this->createApprovals($db);
        $this->protectTransitions($db);

        foreach (self::TABLES as $table) {
            $this->applyRls($db, $table);
        }

        $db->unprepared(<<<'SQL'
            CREATE POLICY p_sys_wakeups_workflow_insert ON tasks.sys_wakeups FOR INSERT TO crm_core_worker
              WITH CHECK (
                wakeup_type IN ('wfl.step_resume','wfl.timer_fire','wfl.approval_sla','wfl.approval_escalate',
                                'wfl.incident_retry','wfl.deactivated_reroute')
                AND entity_type IN ('proc.instance','proc.approval_assignment','proc.incident','org.user')
                AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting(
                    'flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
              );
            GRANT UPDATE (needs_reassignment) ON tasks.tsk_tasks TO crm_core_worker;
            RESET ROLE;
            SQL);
    }

    private function createDefinitions(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE tasks.proc_templates (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), company_id uuid NOT NULL,
                slug varchar(96) NOT NULL, kind text NOT NULL CHECK (kind IN ('task_approval','dag_workflow','smart_process')),
                source text NOT NULL CHECK (source IN ('system','manual','vertical')), vertical_key text,
                blueprint_json jsonb NOT NULL CHECK (jsonb_typeof(blueprint_json) = 'object'),
                UNIQUE (company_id, id), UNIQUE (company_id, slug)
            );
            CREATE TABLE tasks.proc_definitions (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), company_id uuid NOT NULL,
                slug varchar(96) NOT NULL, kind text NOT NULL CHECK (kind IN ('task_approval','dag_workflow','smart_process')),
                source_template_id uuid, trigger_event text, trigger_entity_scope_id uuid, trigger_filter_ast jsonb,
                current_published_version_id uuid, is_active boolean NOT NULL DEFAULT true,
                UNIQUE (company_id, id), UNIQUE (company_id, slug),
                FOREIGN KEY (company_id, source_template_id) REFERENCES tasks.proc_templates (company_id, id)
            );
            CREATE TABLE tasks.proc_versions (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), company_id uuid NOT NULL,
                definition_id uuid NOT NULL, version_no integer NOT NULL CHECK (version_no >= 1),
                status text NOT NULL CHECK (status IN ('draft','published','retired')),
                engine text NOT NULL CHECK (engine IN ('db_dag','temporal')),
                graph_json jsonb NOT NULL CHECK (jsonb_typeof(graph_json) = 'object'),
                graph_hash varchar(96) NOT NULL, validation_digest varchar(96) NOT NULL,
                max_rework_rounds integer NOT NULL DEFAULT 10 CHECK (max_rework_rounds BETWEEN 1 AND 25),
                published_by uuid, published_at timestamptz,
                UNIQUE (company_id, definition_id, version_no),
                UNIQUE (company_id, definition_id, id), UNIQUE (company_id, definition_id, id, engine),
                FOREIGN KEY (company_id, definition_id) REFERENCES tasks.proc_definitions (company_id, id)
            );
            CREATE UNIQUE INDEX uq_proc_versions_published ON tasks.proc_versions (company_id, definition_id)
                WHERE status = 'published';
            ALTER TABLE tasks.proc_definitions ADD CONSTRAINT fk_proc_definitions_current_version FOREIGN KEY (company_id, id, current_published_version_id)
                REFERENCES tasks.proc_versions (company_id, definition_id, id) ON DELETE RESTRICT;
            CREATE TABLE tasks.proc_drafts (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), company_id uuid NOT NULL, definition_id uuid NOT NULL,
                base_version_id uuid, published_version_id uuid, graph_json jsonb NOT NULL,
                trigger_config jsonb NOT NULL DEFAULT '{}', origin text NOT NULL CHECK (origin IN ('studio_ui','template_install','ai_prompt')),
                last_validation jsonb, last_editor uuid NOT NULL, revision integer NOT NULL DEFAULT 1 CHECK (revision >= 1),
                UNIQUE (company_id, definition_id),
                FOREIGN KEY (company_id, definition_id) REFERENCES tasks.proc_definitions (company_id, id) ON DELETE CASCADE,
                FOREIGN KEY (company_id, definition_id, base_version_id) REFERENCES tasks.proc_versions (company_id, definition_id, id),
                FOREIGN KEY (company_id, definition_id, published_version_id) REFERENCES tasks.proc_versions (company_id, definition_id, id)
            );
            SQL);
    }

    private function createRuntime(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE tasks.proc_instances (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), company_id uuid NOT NULL,
                definition_id uuid NOT NULL, version_id uuid NOT NULL, engine text NOT NULL CHECK (engine IN ('db_dag','temporal')),
                operation_id varchar(96) NOT NULL, input_hash varchar(96) NOT NULL,
                external_workflow_id text, external_run_id text,
                status text NOT NULL CHECK (status IN ('running','waiting_approval','waiting_event','completed','rejected','failed','cancelled')),
                subject_type text NOT NULL, subject_id uuid NOT NULL, initiator_id uuid NOT NULL, initiator_dept_id uuid,
                current_round_no integer NOT NULL DEFAULT 1 CHECK (current_round_no >= 1),
                causation_depth integer NOT NULL DEFAULT 0 CHECK (causation_depth BETWEEN 0 AND 5),
                parent_instance_id uuid, event_sequence bigint NOT NULL DEFAULT 0, context_json jsonb NOT NULL DEFAULT '{}', version integer NOT NULL DEFAULT 1 CHECK (version >= 1),
                UNIQUE (company_id, id), UNIQUE (company_id, operation_id),
                FOREIGN KEY (company_id, definition_id, version_id, engine)
                    REFERENCES tasks.proc_versions (company_id, definition_id, id, engine) ON DELETE RESTRICT,
                FOREIGN KEY (company_id, parent_instance_id) REFERENCES tasks.proc_instances (company_id, id)
            );
            CREATE TABLE tasks.proc_tokens (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), company_id uuid NOT NULL, instance_id uuid NOT NULL,
                parent_token_id uuid, fork_node_id text, branch_index integer, current_node_id text NOT NULL,
                status text NOT NULL CHECK (status IN ('active','waiting','waiting_join','joined','completed','cancelled')),
                arrived_branches integer NOT NULL DEFAULT 0 CHECK (arrived_branches >= 0),
                expected_branches integer NOT NULL DEFAULT 0 CHECK (expected_branches >= arrived_branches),
                UNIQUE (company_id, instance_id, id),
                FOREIGN KEY (company_id, instance_id) REFERENCES tasks.proc_instances (company_id, id) ON DELETE CASCADE,
                FOREIGN KEY (company_id, instance_id, parent_token_id) REFERENCES tasks.proc_tokens (company_id, instance_id, id) ON DELETE CASCADE
            );
            CREATE INDEX idx_proc_tokens_active ON tasks.proc_tokens (company_id, instance_id, id) WHERE status = 'active';
            CREATE TABLE tasks.proc_steps (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), company_id uuid NOT NULL, instance_id uuid NOT NULL, token_id uuid NOT NULL,
                node_id text NOT NULL, node_type text NOT NULL, round_no integer NOT NULL CHECK (round_no >= 1),
                status text NOT NULL CHECK (status IN ('running','waiting','completed','rejected','failed','cancelled')),
                fencing_token bigint NOT NULL DEFAULT 1 CHECK (fencing_token >= 1), idempotency_key varchar(96) NOT NULL,
                input_json jsonb, output_json jsonb, signal_operation_id varchar(96), signal_input_hash varchar(96),
                UNIQUE (instance_id, token_id, node_id, round_no), UNIQUE (company_id, idempotency_key),
                UNIQUE (company_id, signal_operation_id), UNIQUE (company_id, instance_id, id),
                FOREIGN KEY (company_id, instance_id, token_id) REFERENCES tasks.proc_tokens (company_id, instance_id, id) ON DELETE CASCADE
            );
            SQL);
    }

    private function createApprovals(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE tasks.proc_approval_steps (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), company_id uuid NOT NULL, instance_id uuid NOT NULL,
                step_id uuid NOT NULL UNIQUE, node_id text NOT NULL, round_no integer NOT NULL CHECK (round_no >= 1),
                topology text NOT NULL CHECK (topology IN ('sequential','parallel_all','parallel_any','quorum')),
                quorum_weight integer NOT NULL CHECK (quorum_weight >= 1),
                total_weight integer NOT NULL CHECK (total_weight >= quorum_weight),
                rework_policy text NOT NULL CHECK (rework_policy IN ('none','restart_all','resume_from_rejecting_step')),
                forbid_self_approval boolean NOT NULL DEFAULT true, allow_delegation boolean NOT NULL DEFAULT false,
                status text NOT NULL CHECK (status IN ('pending','approved','rejected_rework','rejected_final','cancelled')),
                sla_due_at timestamptz, version integer NOT NULL DEFAULT 1 CHECK (version >= 1),
                UNIQUE (company_id, id),
                FOREIGN KEY (company_id, instance_id, step_id) REFERENCES tasks.proc_steps (company_id, instance_id, id) ON DELETE CASCADE
            );
            CREATE INDEX idx_proc_approval_steps_pending
                ON tasks.proc_approval_steps (company_id, instance_id, id) WHERE status = 'pending';
            CREATE TABLE tasks.proc_approval_assignments (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), company_id uuid NOT NULL, approval_step_id uuid NOT NULL,
                order_no integer NOT NULL CHECK (order_no >= 1),
                original_user_id uuid NOT NULL, effective_user_id uuid NOT NULL, acted_by_user_id uuid,
                acting_mode text NOT NULL CHECK (acting_mode IN ('direct','ooo_deputy','delegated','escalated')),
                absence_ref_id uuid, delegation_chain_ids uuid[] NOT NULL DEFAULT '{}' CHECK (cardinality(delegation_chain_ids) <= 3),
                weight integer NOT NULL CHECK (weight >= 1), version integer NOT NULL DEFAULT 1 CHECK (version >= 1),
                status text NOT NULL CHECK (status IN ('queued','pending','approved','rejected','escalated','cancelled_short_circuit','cancelled')),
                spec_json jsonb NOT NULL, sla_due_at timestamptz,
                decision_operation_id varchar(96), decision_input_hash varchar(96),
                UNIQUE (company_id, approval_step_id, order_no), UNIQUE (company_id, decision_operation_id),
                FOREIGN KEY (company_id, approval_step_id) REFERENCES tasks.proc_approval_steps (company_id, id) ON DELETE CASCADE
            );
            CREATE INDEX idx_proc_approval_assignments_inbox
                ON tasks.proc_approval_assignments (company_id, effective_user_id, sla_due_at NULLS LAST)
                WHERE status = 'pending';
            CREATE INDEX idx_proc_approval_assignments_reroute
                ON tasks.proc_approval_assignments (company_id, effective_user_id, id) WHERE status IN ('pending','queued');
            CREATE TABLE tasks.proc_incidents (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), company_id uuid NOT NULL, instance_id uuid NOT NULL,
                step_id uuid NOT NULL, error_code text NOT NULL, message text NOT NULL,
                details_json jsonb NOT NULL DEFAULT '{}',
                status text NOT NULL CHECK (status IN ('retrying','open_manual','resolved','cancelled')),
                retry_count integer NOT NULL DEFAULT 0 CHECK (retry_count BETWEEN 0 AND 8),
                max_retries integer NOT NULL DEFAULT 8 CHECK (max_retries = 8), next_retry_at timestamptz,
                UNIQUE (company_id, step_id),
                FOREIGN KEY (company_id, instance_id, step_id) REFERENCES tasks.proc_steps (company_id, instance_id, id) ON DELETE CASCADE
            );
            SQL);
    }

    private function protectTransitions(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION tasks.proc_instances_pin_version() RETURNS trigger LANGUAGE plpgsql
            SET search_path = pg_catalog, tasks, pg_temp AS $$
            BEGIN
                IF NEW.version_id IS DISTINCT FROM OLD.version_id OR NEW.engine IS DISTINCT FROM OLD.engine THEN
                    RAISE EXCEPTION 'Workflow instance version and engine are pinned' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER trg_proc_instances_pin_version BEFORE UPDATE ON tasks.proc_instances
                FOR EACH ROW EXECUTE FUNCTION tasks.proc_instances_pin_version();

            CREATE FUNCTION tasks.proc_versions_immutable() RETURNS trigger LANGUAGE plpgsql
            SET search_path = pg_catalog, tasks, pg_temp AS $$
            BEGIN
                IF OLD.status IN ('published','retired') AND (
                    ROW(NEW.graph_json, NEW.graph_hash, NEW.engine, NEW.validation_digest, NEW.max_rework_rounds)
                        IS DISTINCT FROM ROW(OLD.graph_json, OLD.graph_hash, OLD.engine, OLD.validation_digest, OLD.max_rework_rounds)
                    OR NEW.status = 'draft' OR (OLD.status = 'retired' AND NEW.status <> 'retired')
                ) THEN
                    RAISE EXCEPTION 'Published workflow graph is immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER trg_proc_versions_immutable BEFORE UPDATE ON tasks.proc_versions
                FOR EACH ROW EXECUTE FUNCTION tasks.proc_versions_immutable();

            CREATE FUNCTION tasks.proc_require_state_machine() RETURNS trigger LANGUAGE plpgsql
            SET search_path = pg_catalog, tasks, pg_temp AS $$
            BEGIN
                IF NEW.status IS DISTINCT FROM OLD.status
                    AND NULLIF(pg_catalog.current_setting('flexcrm.fsm_guard_token', true), '') IS NULL THEN
                    RAISE EXCEPTION 'Workflow transition requires StateMachine::fire' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END $$;
            SQL);
        foreach (['proc_instances', 'proc_tokens', 'proc_steps', 'proc_approval_steps', 'proc_approval_assignments', 'proc_incidents'] as $table) {
            $db->unprepared("CREATE TRIGGER trg_{$table}_fsm BEFORE UPDATE OF status ON tasks.{$table}
                FOR EACH ROW EXECUTE FUNCTION tasks.proc_require_state_machine()");
        }
    }

    private function applyRls(Connection $db, string $table): void
    {
        $visible = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting(
                'flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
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
            CREATE POLICY p_{$table}_insert ON tasks.{$table} FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK ({$active});
            CREATE POLICY p_{$table}_update ON tasks.{$table} FOR UPDATE TO crm_core_runtime, crm_core_worker USING ({$active}) WITH CHECK ({$active});
            CREATE POLICY p_{$table}_delete ON tasks.{$table} FOR DELETE TO crm_core_runtime USING ({$active});
            CREATE POLICY p_{$table}_system ON tasks.{$table} AS PERMISSIVE FOR ALL TO crm_core_maintenance
              USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
              WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
        if (!in_array($table, ['proc_templates', 'proc_definitions', 'proc_drafts'], true)) {
            $privileges = $table === 'proc_versions' ? 'SELECT' : 'SELECT, INSERT, UPDATE';
            $db->unprepared("GRANT {$privileges} ON tasks.{$table} TO crm_core_worker");
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = DB::connection($this->getConnection());
        $db->unprepared('SET LOCAL ROLE crm_core_owner');
        $db->unprepared('REVOKE UPDATE (needs_reassignment) ON tasks.tsk_tasks FROM crm_core_worker');
        $db->unprepared('DROP POLICY p_sys_wakeups_workflow_insert ON tasks.sys_wakeups');
        $db->unprepared('ALTER TABLE tasks.proc_definitions DROP CONSTRAINT fk_proc_definitions_current_version');
        foreach (array_reverse(self::TABLES) as $table) {
            $db->unprepared("DROP TABLE tasks.{$table}");
        }
        foreach (['proc_instances_pin_version', 'proc_versions_immutable', 'proc_require_state_machine'] as $function) {
            $db->unprepared("DROP FUNCTION tasks.{$function}()");
        }
        $db->unprepared('RESET ROLE');
    }
};
