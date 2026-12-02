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
        'tsk_task_types', 'tsk_projects', 'tsk_stages', 'tsk_sprints', 'tsk_tasks',
        'tsk_task_targets', 'tsk_task_coassignees', 'tsk_task_watchers', 'tsk_checklist_items',
        'tsk_timers', 'tsk_time_logs', 'tsk_user_performance_daily',
    ];


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = $this->connection();
        $db->unprepared("SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '60s'; SET LOCAL ROLE crm_core_owner");
        $this->createPlanningTables($db);
        $this->createTaskTables($db);
        $this->createTimeAndPerformanceTables($db);
        $this->createGuards($db);
        $this->applyAllRls($db);
        $db->unprepared(<<<'SQL'
            GRANT SELECT ON tasks.tsk_tasks TO crm_core_worker;
            GRANT UPDATE (overdue_at, event_sequence) ON tasks.tsk_tasks TO crm_core_worker;
            GRANT SELECT ON tasks.tsk_time_logs TO crm_core_worker;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_user_performance_daily TO crm_core_worker;
            RESET ROLE;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = $this->connection();
        $tables = implode(', tasks.', array_reverse(self::TABLES));
        $db->unprepared("SET LOCAL ROLE crm_core_owner;
            DROP FUNCTION tasks.apply_task_transition(uuid, uuid, bigint, text, text);
            DROP TABLE tasks.$tables;
            DROP FUNCTION tasks.guard_task_status(), tasks.require_task_transition_events(), tasks.enforce_task_type_depth();
            RESET ROLE");
    }

    private function connection(): Connection
    {
        $db = DB::connection($this->getConnection());
        if ($db->transactionLevel() !== 1 || $db->scalar(
            "SELECT pg_catalog.current_setting('server_version_num')::int / 10000 = 19", [], false,
        ) !== true) {
            throw new RuntimeException('Tasks migration requires a PostgreSQL 19 transaction.');
        }

        return $db;
    }

    private function createPlanningTables(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE tasks.tsk_task_types (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                slug text NOT NULL CHECK (btrim(slug) <> ''),
                parent_type_id uuid,
                is_root boolean GENERATED ALWAYS AS (parent_type_id IS NULL) STORED,
                parent_must_be_root boolean GENERATED ALWAYS AS (true) STORED,
                field_schema_id uuid,
                default_proc_def_id uuid,
                proc_trigger_mode text,
                requires_acceptance boolean NOT NULL DEFAULT false,
                source text NOT NULL DEFAULT 'custom' CHECK (source IN ('system', 'custom', 'vertical')),
                vertical_key text,
                is_archived boolean NOT NULL DEFAULT false,
                UNIQUE (company_id, id),
                UNIQUE (company_id, id, is_root),
                UNIQUE (company_id, slug),
                FOREIGN KEY (company_id, parent_type_id, parent_must_be_root)
                    REFERENCES tasks.tsk_task_types (company_id, id, is_root) ON DELETE RESTRICT
            );
            CREATE INDEX tsk_task_type_parent_idx ON tasks.tsk_task_types (company_id, parent_type_id);

            CREATE TABLE tasks.tsk_projects (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                code text NOT NULL CHECK (code ~ '^[A-Z0-9_-]{2,16}$'),
                name text NOT NULL CHECK (btrim(name) <> ''),
                description text,
                owner_id uuid,
                department_id uuid,
                group_id uuid,
                default_task_type_id uuid,
                auto_schedule_dag boolean NOT NULL DEFAULT false,
                status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived')),
                UNIQUE (company_id, id),
                UNIQUE (company_id, code),
                FOREIGN KEY (company_id, default_task_type_id) REFERENCES tasks.tsk_task_types (company_id, id)
            );

            CREATE TABLE tasks.tsk_stages (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                project_id uuid NOT NULL,
                task_type_id uuid,
                name text NOT NULL CHECK (btrim(name) <> ''),
                auto_status text CHECK (auto_status IN ('open', 'in_progress', 'waiting', 'review', 'done', 'cancelled')),
                required_field_keys text[] NOT NULL DEFAULT '{}',
                sort_order integer NOT NULL DEFAULT 0,
                wip_limit integer CHECK (wip_limit > 0),
                UNIQUE (company_id, project_id, id),
                FOREIGN KEY (company_id, project_id) REFERENCES tasks.tsk_projects (company_id, id) ON DELETE CASCADE,
                FOREIGN KEY (company_id, task_type_id) REFERENCES tasks.tsk_task_types (company_id, id) ON DELETE CASCADE
            );

            CREATE TABLE tasks.tsk_sprints (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                project_id uuid NOT NULL,
                name text NOT NULL CHECK (btrim(name) <> ''),
                goal text,
                status text NOT NULL DEFAULT 'planned' CHECK (status IN ('planned', 'active', 'closed')),
                starts_at timestamptz NOT NULL,
                ends_at timestamptz NOT NULL CHECK (ends_at > starts_at),
                UNIQUE (company_id, project_id, id),
                FOREIGN KEY (company_id, project_id) REFERENCES tasks.tsk_projects (company_id, id) ON DELETE CASCADE
            );
            CREATE UNIQUE INDEX tsk_sprints_one_active_per_project
                ON tasks.tsk_sprints (company_id, project_id) WHERE status = 'active';
            SQL);
    }

    private function createTaskTables(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE tasks.tsk_tasks (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                project_id uuid,
                stage_id uuid,
                sprint_id uuid,
                parent_task_id uuid,
                task_type_id uuid,
                proc_instance_id uuid,
                recurrence_rule_id uuid,
                occurrence_key text,
                recurrence_detached boolean NOT NULL DEFAULT false,
                title text NOT NULL CHECK (btrim(title) <> ''),
                description text,
                status text NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'in_progress', 'waiting', 'review', 'done', 'cancelled')),
                priority integer NOT NULL DEFAULT 0,
                requires_acceptance boolean NOT NULL DEFAULT false,
                author_id uuid NOT NULL,
                assignee_id uuid NOT NULL,
                department_id uuid,
                custom_data jsonb NOT NULL DEFAULT '{}' CHECK (jsonb_typeof(custom_data) = 'object'),
                planned_start_at timestamptz,
                due_at timestamptz,
                started_at timestamptz,
                submitted_at timestamptz,
                completed_at timestamptz,
                overdue_at timestamptz,
                completion_on_time boolean NOT NULL DEFAULT false,
                submission_times timestamptz[] NOT NULL DEFAULT '{}',
                rejection_times timestamptz[] NOT NULL DEFAULT '{}',
                reject_reason text,
                estimated_minutes integer CHECK (estimated_minutes >= 0),
                rework_count integer NOT NULL DEFAULT 0 CHECK (rework_count >= 0),
                needs_reassignment boolean NOT NULL DEFAULT false,
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                event_sequence bigint NOT NULL DEFAULT 0 CHECK (event_sequence >= 0),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                deleted_at timestamptz,
                UNIQUE (company_id, id),
                CHECK (project_id IS NOT NULL OR (stage_id IS NULL AND sprint_id IS NULL)),
                FOREIGN KEY (company_id, project_id) REFERENCES tasks.tsk_projects (company_id, id),
                FOREIGN KEY (company_id, project_id, stage_id) REFERENCES tasks.tsk_stages (company_id, project_id, id),
                FOREIGN KEY (company_id, project_id, sprint_id) REFERENCES tasks.tsk_sprints (company_id, project_id, id),
                FOREIGN KEY (company_id, parent_task_id) REFERENCES tasks.tsk_tasks (company_id, id),
                FOREIGN KEY (company_id, task_type_id) REFERENCES tasks.tsk_task_types (company_id, id)
            );
            CREATE INDEX tsk_tasks_assignee_idx ON tasks.tsk_tasks
                (company_id, assignee_id, status, (COALESCE(due_at, '-infinity'::timestamptz)) DESC, id DESC);
            CREATE UNIQUE INDEX tsk_tasks_occurrence_idx ON tasks.tsk_tasks (company_id, recurrence_rule_id, occurrence_key)
                WHERE recurrence_rule_id IS NOT NULL;

            CREATE TABLE tasks.tsk_task_targets (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                task_id uuid NOT NULL,
                target_type text NOT NULL CHECK (target_type IN ('deal', 'request', 'company', 'work_order')),
                target_id uuid NOT NULL,
                UNIQUE (company_id, task_id, target_type, target_id),
                FOREIGN KEY (company_id, task_id) REFERENCES tasks.tsk_tasks (company_id, id) ON DELETE CASCADE
            );
            CREATE INDEX tsk_task_targets_reverse_idx ON tasks.tsk_task_targets (company_id, target_type, target_id);

            CREATE TABLE tasks.tsk_task_coassignees (
                company_id uuid NOT NULL,
                task_id uuid NOT NULL,
                user_id uuid NOT NULL,
                added_by uuid NOT NULL,
                PRIMARY KEY (company_id, task_id, user_id),
                FOREIGN KEY (company_id, task_id) REFERENCES tasks.tsk_tasks (company_id, id) ON DELETE CASCADE
            );
            CREATE TABLE tasks.tsk_task_watchers (
                company_id uuid NOT NULL,
                task_id uuid NOT NULL,
                user_id uuid NOT NULL,
                PRIMARY KEY (company_id, task_id, user_id),
                FOREIGN KEY (company_id, task_id) REFERENCES tasks.tsk_tasks (company_id, id) ON DELETE CASCADE
            );
            CREATE TABLE tasks.tsk_checklist_items (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                task_id uuid NOT NULL,
                title text NOT NULL CHECK (btrim(title) <> ''),
                is_completed boolean NOT NULL DEFAULT false,
                completed_by_user_id uuid,
                completed_at timestamptz,
                sort_order integer NOT NULL DEFAULT 0,
                CHECK ((is_completed AND completed_by_user_id IS NOT NULL AND completed_at IS NOT NULL)
                    OR (NOT is_completed AND completed_by_user_id IS NULL AND completed_at IS NULL)),
                FOREIGN KEY (company_id, task_id) REFERENCES tasks.tsk_tasks (company_id, id) ON DELETE CASCADE
            );
            CREATE INDEX tsk_checklist_task_idx ON tasks.tsk_checklist_items (company_id, task_id, sort_order, id);
            SQL);
    }

    private function createTimeAndPerformanceTables(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE tasks.tsk_timers (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                task_id uuid NOT NULL,
                user_id uuid NOT NULL,
                started_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                stopped_at timestamptz CHECK (stopped_at > started_at),
                UNIQUE (company_id, id, task_id, user_id),
                FOREIGN KEY (company_id, task_id) REFERENCES tasks.tsk_tasks (company_id, id)
            );
            CREATE UNIQUE INDEX tsk_timers_one_active_per_user
                ON tasks.tsk_timers (company_id, user_id) WHERE stopped_at IS NULL;

            CREATE TABLE tasks.tsk_time_logs (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                task_id uuid NOT NULL,
                user_id uuid NOT NULL,
                timer_id uuid,
                started_at timestamptz NOT NULL,
                stopped_at timestamptz NOT NULL CHECK (stopped_at > started_at),
                duration_seconds integer NOT NULL CHECK (duration_seconds BETWEEN 1 AND 86400),
                source text NOT NULL CHECK (source IN ('timer', 'manual')),
                CHECK ((source = 'timer') = (timer_id IS NOT NULL)),
                UNIQUE (company_id, timer_id),
                FOREIGN KEY (company_id, task_id) REFERENCES tasks.tsk_tasks (company_id, id),
                FOREIGN KEY (company_id, timer_id, task_id, user_id)
                    REFERENCES tasks.tsk_timers (company_id, id, task_id, user_id)
            );
            CREATE INDEX tsk_time_logs_stat_date_idx ON tasks.tsk_time_logs (company_id, stopped_at, user_id);

            CREATE TABLE tasks.tsk_user_performance_daily (
                company_id uuid NOT NULL,
                user_id uuid NOT NULL,
                stat_date date NOT NULL,
                assigned bigint NOT NULL DEFAULT 0 CHECK (assigned >= 0),
                submitted bigint NOT NULL DEFAULT 0 CHECK (submitted >= 0),
                completed bigint NOT NULL DEFAULT 0 CHECK (completed >= 0),
                on_time bigint NOT NULL DEFAULT 0 CHECK (on_time >= 0),
                overdue bigint NOT NULL DEFAULT 0 CHECK (overdue >= 0),
                rework_reject bigint NOT NULL DEFAULT 0 CHECK (rework_reject >= 0),
                logged_seconds bigint NOT NULL DEFAULT 0 CHECK (logged_seconds >= 0),
                PRIMARY KEY (company_id, user_id, stat_date)
            );
            CREATE INDEX tsk_performance_day_idx ON tasks.tsk_user_performance_daily (company_id, stat_date, user_id);
            SQL);
    }

    private function createGuards(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION tasks.enforce_task_type_depth() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, tasks, pg_temp AS $$
            BEGIN
                IF NEW.parent_type_id IS NOT NULL AND (
                    NEW.parent_type_id = NEW.id
                    OR EXISTS (SELECT 1 FROM tasks.tsk_task_types p
                        WHERE p.company_id = NEW.company_id AND p.id = NEW.parent_type_id AND NOT p.is_root)
                    OR EXISTS (SELECT 1 FROM tasks.tsk_task_types c
                        WHERE c.company_id = NEW.company_id AND c.parent_type_id = NEW.id)
                ) THEN
                    RAISE EXCEPTION 'tsk_task_type_depth' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER trg_tsk_task_types_depth BEFORE INSERT OR UPDATE OF parent_type_id, company_id, id
                ON tasks.tsk_task_types FOR EACH ROW EXECUTE FUNCTION tasks.enforce_task_type_depth();

            CREATE FUNCTION tasks.guard_task_status() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, tasks, pg_temp AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND NEW.status IS NOT DISTINCT FROM OLD.status THEN
                    RETURN NEW;
                END IF;
                IF (TG_OP = 'INSERT' AND NEW.status <> 'open')
                    OR (TG_OP = 'UPDATE' AND current_user <> 'crm_core_owner') THEN
                    RAISE EXCEPTION 'tsk_state_machine_required' USING ERRCODE = '42501';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER trg_tsk_tasks_status BEFORE INSERT OR UPDATE OF status
                ON tasks.tsk_tasks FOR EACH ROW EXECUTE FUNCTION tasks.guard_task_status();

            CREATE FUNCTION tasks.apply_task_transition(
                p_company uuid, p_task uuid, p_version bigint, p_action text, p_reason text
            ) RETURNS bigint
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, tasks, pg_temp AS $$
            DECLARE
                task tasks.tsk_tasks%ROWTYPE;
                actor uuid := NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid;
                next_status text;
                transition_at timestamptz := clock_timestamp();
                completing boolean;
                on_time boolean;
                newly_overdue boolean;
                day_utc date;
            BEGIN
                IF actor IS NULL OR p_company IS DISTINCT FROM NULLIF(current_setting('flexcrm.company_id', true), '')::uuid THEN
                    RAISE EXCEPTION 'tsk_state_machine_required' USING ERRCODE = '42501';
                END IF;
                SELECT * INTO task FROM tasks.tsk_tasks
                    WHERE company_id = p_company AND id = p_task AND version = p_version AND deleted_at IS NULL
                    FOR UPDATE;
                IF NOT FOUND THEN
                    RETURN NULL;
                END IF;

                next_status := CASE
                    WHEN p_action = 'start' AND task.status = 'open' THEN 'in_progress'
                    WHEN p_action = 'pause' AND task.status = 'in_progress' THEN 'waiting'
                    WHEN p_action = 'resume' AND task.status = 'waiting' THEN 'in_progress'
                    WHEN p_action = 'submit' AND task.status = 'in_progress' THEN 'review'
                    WHEN p_action = 'accept' AND task.status = 'review' THEN 'done'
                    WHEN p_action = 'reject' AND task.status = 'review' THEN 'in_progress'
                    WHEN p_action = 'complete' AND task.status = 'in_progress' AND NOT task.requires_acceptance THEN 'done'
                    WHEN p_action = 'cancel' AND task.status IN ('open', 'in_progress', 'waiting', 'review') THEN 'cancelled'
                END;
                IF next_status IS NULL
                    OR (p_action = 'reject' AND (NULLIF(btrim(p_reason), '') IS NULL OR length(p_reason) > 2000)) THEN
                    RAISE EXCEPTION 'tsk_invalid_transition' USING ERRCODE = '23514';
                END IF;
                IF p_action IN ('submit', 'complete') AND actor <> task.assignee_id THEN
                    RAISE EXCEPTION 'tsk_assignee_only' USING ERRCODE = '42501';
                END IF;
                IF p_action IN ('accept', 'reject') AND actor <> task.author_id AND NOT EXISTS (
                    SELECT 1 FROM access.acc_user_role_assignments AS a
                    JOIN access.acc_roles AS r ON r.id = a.role_id
                    JOIN access.acc_role_permissions AS p ON p.role_id = r.id
                    WHERE a.company_id = p_company AND a.principal_type = 'user' AND a.principal_id = actor
                        AND a.role_id = NULLIF(current_setting('flexcrm.active_role_id', true), '')::uuid
                        AND a.revoked_at IS NULL AND (a.expires_at IS NULL OR a.expires_at > statement_timestamp())
                        AND NOT r.is_archived AND r.deleted_at IS NULL
                        AND p.permission_key = 'tsk.task.accept' AND p.effect = 'allow'
                        AND coalesce(p.condition_json -> 'task_accept_author_only', 'false'::jsonb) <> 'true'::jsonb
                ) THEN
                    RAISE EXCEPTION 'tsk_review_forbidden' USING ERRCODE = '42501';
                END IF;

                completing := next_status = 'done';
                on_time := completing AND coalesce(transition_at <= task.due_at, false);
                newly_overdue := completing AND coalesce(transition_at > task.due_at, false) AND task.overdue_at IS NULL;
                UPDATE tasks.tsk_tasks
                    SET status = next_status, version = task.version + 1,
                        started_at = CASE WHEN p_action = 'start' THEN transition_at ELSE task.started_at END,
                        submitted_at = CASE WHEN p_action = 'submit' THEN transition_at ELSE task.submitted_at END,
                        submission_times = CASE WHEN p_action = 'submit' THEN array_append(task.submission_times, transition_at)
                            ELSE task.submission_times END,
                        rejection_times = CASE WHEN p_action = 'reject' THEN array_append(task.rejection_times, transition_at)
                            ELSE task.rejection_times END,
                        rework_count = task.rework_count + (p_action = 'reject')::int,
                        reject_reason = CASE WHEN p_action = 'reject' THEN p_reason ELSE task.reject_reason END,
                        completed_at = CASE WHEN completing THEN transition_at ELSE task.completed_at END,
                        completion_on_time = CASE WHEN completing THEN on_time ELSE task.completion_on_time END,
                        overdue_at = CASE WHEN newly_overdue THEN transition_at ELSE task.overdue_at END
                    WHERE company_id = p_company AND id = p_task;

                IF completing OR p_action IN ('submit', 'reject') THEN
                    IF current_setting('transaction_isolation') <> 'read committed' THEN
                        RAISE EXCEPTION 'tsk_projection_requires_read_committed' USING ERRCODE = '25001';
                    END IF;
                    day_utc := (transition_at AT TIME ZONE 'UTC')::date;
                    PERFORM pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended('tasks.kpi:' || p_company::text || ':' || to_char(day_utc, 'YYYY-MM-DD'), 6301));
                    INSERT INTO tasks.tsk_user_performance_daily AS kpi
                        (company_id, user_id, stat_date, submitted, completed, on_time, overdue, rework_reject)
                    VALUES (p_company, task.assignee_id, day_utc, (p_action = 'submit')::int, completing::int,
                        on_time::int, newly_overdue::int, (p_action = 'reject')::int)
                    ON CONFLICT (company_id, user_id, stat_date) DO UPDATE SET
                        submitted = kpi.submitted + EXCLUDED.submitted, completed = kpi.completed + EXCLUDED.completed,
                        on_time = kpi.on_time + EXCLUDED.on_time, overdue = kpi.overdue + EXCLUDED.overdue,
                        rework_reject = kpi.rework_reject + EXCLUDED.rework_reject;
                END IF;
                RETURN task.version + 1;
            END;
            $$;

            -- The application publishes with OutboxWriter in the same transaction. A bare function call
            -- cannot commit a status change without the corresponding task events.
            CREATE FUNCTION tasks.require_task_transition_events() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, tasks, pg_temp AS $$
            DECLARE
                action text := CASE NEW.status
                    WHEN 'in_progress' THEN CASE OLD.status WHEN 'open' THEN 'start' WHEN 'waiting' THEN 'resume' ELSE 'reject' END
                    WHEN 'waiting' THEN 'pause'
                    WHEN 'review' THEN 'submit'
                    WHEN 'done' THEN CASE OLD.status WHEN 'review' THEN 'accept' ELSE 'complete' END
                    WHEN 'cancelled' THEN 'cancel'
                END;
                required_events text[] := ARRAY['tsk.task.status_changed'] || CASE action
                    WHEN 'submit' THEN ARRAY['tsk.task.submitted_for_review']
                    WHEN 'accept' THEN ARRAY['tsk.task.accepted', 'tsk.task.completed']
                    WHEN 'reject' THEN ARRAY['tsk.task.rejected']
                    WHEN 'complete' THEN ARRAY['tsk.task.completed']
                    ELSE ARRAY[]::text[]
                END;
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM unnest(required_events) AS required(kind)
                    WHERE NOT EXISTS (
                        SELECT 1 FROM integration.events AS event
                        WHERE event.tx_id = pg_current_xact_id() AND event.company_id = NEW.company_id
                            AND event.created_at >= transaction_timestamp()
                            AND event.producer_cell = 'crm' AND event.routing_scope = 'intra_account'
                            AND event.stream_key = 'tsk:task:' || NEW.id::text AND event.revision = NEW.version
                            AND event.event_type = required.kind AND event.actor_id IS NOT DISTINCT FROM
                                NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid
                            AND event.payload_jcs @> jsonb_build_object('company_id', NEW.company_id, 'task_id', NEW.id,
                                'assignee_id', NEW.assignee_id, 'from_status', OLD.status, 'status', NEW.status, 'action', action)
                            AND 2 = (
                                SELECT count(*) FROM integration.deliveries AS delivery
                                WHERE delivery.created_at = event.created_at AND delivery.event_created_at = event.created_at
                                    AND delivery.event_id = event.event_id AND delivery.consumer_name IN ('comms', 'ai')
                            )
                    )
                ) THEN
                    RAISE EXCEPTION 'tsk_transition_events_required' USING ERRCODE = '42501';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER trg_tsk_task_transition_events AFTER UPDATE ON tasks.tsk_tasks
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (OLD.status IS DISTINCT FROM NEW.status)
                EXECUTE FUNCTION tasks.require_task_transition_events();

            REVOKE ALL ON FUNCTION tasks.enforce_task_type_depth(), tasks.guard_task_status(),
                tasks.require_task_transition_events(), tasks.apply_task_transition(uuid, uuid, bigint, text, text)
                FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT EXECUTE ON FUNCTION tasks.apply_task_transition(uuid, uuid, bigint, text, text)
                TO crm_core_runtime;
            SQL);
    }

    private function applyAllRls(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_task_types ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.tsk_task_types FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.tsk_task_types FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_task_types TO crm_core_runtime, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT ON tasks.tsk_task_types TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY p_tsk_task_types_select ON tasks.tsk_task_types FOR SELECT TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_types_insert ON tasks.tsk_task_types FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_types_update ON tasks.tsk_task_types FOR UPDATE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])) WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_types_delete ON tasks.tsk_task_types FOR DELETE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_types_system_select ON tasks.tsk_task_types FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_task_types_system_insert ON tasks.tsk_task_types FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_task_types_system_update ON tasks.tsk_task_types FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_task_types_system_delete ON tasks.tsk_task_types FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_projects ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.tsk_projects FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.tsk_projects FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_projects TO crm_core_runtime, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT ON tasks.tsk_projects TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY p_tsk_projects_select ON tasks.tsk_projects FOR SELECT TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_projects_insert ON tasks.tsk_projects FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_projects_update ON tasks.tsk_projects FOR UPDATE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])) WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_projects_delete ON tasks.tsk_projects FOR DELETE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_projects_system_select ON tasks.tsk_projects FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_projects_system_insert ON tasks.tsk_projects FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_projects_system_update ON tasks.tsk_projects FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_projects_system_delete ON tasks.tsk_projects FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_stages ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.tsk_stages FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.tsk_stages FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_stages TO crm_core_runtime, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT ON tasks.tsk_stages TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY p_tsk_stages_select ON tasks.tsk_stages FOR SELECT TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_stages_insert ON tasks.tsk_stages FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_stages_update ON tasks.tsk_stages FOR UPDATE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])) WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_stages_delete ON tasks.tsk_stages FOR DELETE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_stages_system_select ON tasks.tsk_stages FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_stages_system_insert ON tasks.tsk_stages FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_stages_system_update ON tasks.tsk_stages FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_stages_system_delete ON tasks.tsk_stages FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_sprints ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.tsk_sprints FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.tsk_sprints FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_sprints TO crm_core_runtime, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT ON tasks.tsk_sprints TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY p_tsk_sprints_select ON tasks.tsk_sprints FOR SELECT TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_sprints_insert ON tasks.tsk_sprints FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_sprints_update ON tasks.tsk_sprints FOR UPDATE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])) WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_sprints_delete ON tasks.tsk_sprints FOR DELETE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_sprints_system_select ON tasks.tsk_sprints FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_sprints_system_insert ON tasks.tsk_sprints FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_sprints_system_update ON tasks.tsk_sprints FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_sprints_system_delete ON tasks.tsk_sprints FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_tasks ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.tsk_tasks FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.tsk_tasks FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, DELETE ON tasks.tsk_tasks TO crm_core_runtime;
            GRANT UPDATE (project_id, stage_id, sprint_id, parent_task_id, task_type_id, proc_instance_id,
                recurrence_rule_id, occurrence_key, recurrence_detached, title, description, priority, requires_acceptance,
                department_id, custom_data, planned_start_at, due_at,
                estimated_minutes, needs_reassignment, version, event_sequence, deleted_at)
                ON tasks.tsk_tasks TO crm_core_runtime;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_tasks TO crm_core_maintenance, crm_core_migrator;
            GRANT SELECT ON tasks.tsk_tasks TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY p_tsk_tasks_select ON tasks.tsk_tasks FOR SELECT TO crm_core_runtime, crm_core_worker, crm_core_owner USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_tasks_insert ON tasks.tsk_tasks FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_tasks_update ON tasks.tsk_tasks FOR UPDATE TO crm_core_runtime, crm_core_worker, crm_core_owner USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])) WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_tasks_delete ON tasks.tsk_tasks FOR DELETE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_tasks_system_select ON tasks.tsk_tasks FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_tasks_system_insert ON tasks.tsk_tasks FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_tasks_system_update ON tasks.tsk_tasks FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_tasks_system_delete ON tasks.tsk_tasks FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_task_targets ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.tsk_task_targets FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.tsk_task_targets FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_task_targets TO crm_core_runtime, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT ON tasks.tsk_task_targets TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY p_tsk_task_targets_select ON tasks.tsk_task_targets FOR SELECT TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_targets_insert ON tasks.tsk_task_targets FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_targets_update ON tasks.tsk_task_targets FOR UPDATE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])) WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_targets_delete ON tasks.tsk_task_targets FOR DELETE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_targets_system_select ON tasks.tsk_task_targets FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_task_targets_system_insert ON tasks.tsk_task_targets FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_task_targets_system_update ON tasks.tsk_task_targets FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_task_targets_system_delete ON tasks.tsk_task_targets FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_task_coassignees ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.tsk_task_coassignees FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.tsk_task_coassignees FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_task_coassignees TO crm_core_runtime, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT ON tasks.tsk_task_coassignees TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY p_tsk_task_coassignees_select ON tasks.tsk_task_coassignees FOR SELECT TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_coassignees_insert ON tasks.tsk_task_coassignees FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_coassignees_update ON tasks.tsk_task_coassignees FOR UPDATE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])) WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_coassignees_delete ON tasks.tsk_task_coassignees FOR DELETE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_coassignees_system_select ON tasks.tsk_task_coassignees FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_task_coassignees_system_insert ON tasks.tsk_task_coassignees FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_task_coassignees_system_update ON tasks.tsk_task_coassignees FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_task_coassignees_system_delete ON tasks.tsk_task_coassignees FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_task_watchers ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.tsk_task_watchers FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.tsk_task_watchers FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_task_watchers TO crm_core_runtime, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT ON tasks.tsk_task_watchers TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY p_tsk_task_watchers_select ON tasks.tsk_task_watchers FOR SELECT TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_watchers_insert ON tasks.tsk_task_watchers FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_watchers_update ON tasks.tsk_task_watchers FOR UPDATE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])) WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_watchers_delete ON tasks.tsk_task_watchers FOR DELETE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_task_watchers_system_select ON tasks.tsk_task_watchers FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_task_watchers_system_insert ON tasks.tsk_task_watchers FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_task_watchers_system_update ON tasks.tsk_task_watchers FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_task_watchers_system_delete ON tasks.tsk_task_watchers FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_checklist_items ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.tsk_checklist_items FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.tsk_checklist_items FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_checklist_items TO crm_core_runtime, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT ON tasks.tsk_checklist_items TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY p_tsk_checklist_items_select ON tasks.tsk_checklist_items FOR SELECT TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_checklist_items_insert ON tasks.tsk_checklist_items FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_checklist_items_update ON tasks.tsk_checklist_items FOR UPDATE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])) WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_checklist_items_delete ON tasks.tsk_checklist_items FOR DELETE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_checklist_items_system_select ON tasks.tsk_checklist_items FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_checklist_items_system_insert ON tasks.tsk_checklist_items FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_checklist_items_system_update ON tasks.tsk_checklist_items FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_checklist_items_system_delete ON tasks.tsk_checklist_items FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_timers ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.tsk_timers FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.tsk_timers FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_timers TO crm_core_runtime, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT ON tasks.tsk_timers TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY p_tsk_timers_select ON tasks.tsk_timers FOR SELECT TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_timers_insert ON tasks.tsk_timers FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_timers_update ON tasks.tsk_timers FOR UPDATE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])) WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_timers_delete ON tasks.tsk_timers FOR DELETE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_timers_system_select ON tasks.tsk_timers FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_timers_system_insert ON tasks.tsk_timers FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_timers_system_update ON tasks.tsk_timers FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_timers_system_delete ON tasks.tsk_timers FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_time_logs ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.tsk_time_logs FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.tsk_time_logs FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_time_logs TO crm_core_runtime, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT ON tasks.tsk_time_logs TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY p_tsk_time_logs_select ON tasks.tsk_time_logs FOR SELECT TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_time_logs_insert ON tasks.tsk_time_logs FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_time_logs_update ON tasks.tsk_time_logs FOR UPDATE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])) WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_time_logs_delete ON tasks.tsk_time_logs FOR DELETE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_time_logs_system_select ON tasks.tsk_time_logs FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_time_logs_system_insert ON tasks.tsk_time_logs FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_time_logs_system_update ON tasks.tsk_time_logs FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_time_logs_system_delete ON tasks.tsk_time_logs FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_user_performance_daily ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.tsk_user_performance_daily FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.tsk_user_performance_daily FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON tasks.tsk_user_performance_daily TO crm_core_runtime, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT ON tasks.tsk_user_performance_daily TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY p_tsk_user_performance_daily_select ON tasks.tsk_user_performance_daily FOR SELECT TO crm_core_runtime, crm_core_worker, crm_core_owner USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_user_performance_daily_insert ON tasks.tsk_user_performance_daily FOR INSERT TO crm_core_runtime, crm_core_worker, crm_core_owner WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_user_performance_daily_update ON tasks.tsk_user_performance_daily FOR UPDATE TO crm_core_runtime, crm_core_worker, crm_core_owner USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])) WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_user_performance_daily_delete ON tasks.tsk_user_performance_daily FOR DELETE TO crm_core_runtime, crm_core_worker USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
            CREATE POLICY p_tsk_user_performance_daily_system_select ON tasks.tsk_user_performance_daily FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_user_performance_daily_system_insert ON tasks.tsk_user_performance_daily FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_user_performance_daily_system_update ON tasks.tsk_user_performance_daily FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_tsk_user_performance_daily_system_delete ON tasks.tsk_user_performance_daily FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            GRANT MAINTAIN ON ALL TABLES IN SCHEMA tasks TO crm_core_maintenance;
            SQL);
    }
};
