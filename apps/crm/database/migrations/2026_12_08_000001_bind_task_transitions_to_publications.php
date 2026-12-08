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
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        // The FSM runs as the schema owner under FORCE RLS, including its synchronous KPI update.
        $company = <<<'SQL'
            company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
            AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            SQL;
        $db->unprepared(<<<SQL
            CREATE POLICY tsk_tasks_fsm_read ON tasks.tsk_tasks FOR SELECT TO crm_core_owner USING ($company);
            CREATE POLICY tsk_tasks_fsm_update ON tasks.tsk_tasks FOR UPDATE TO crm_core_owner USING ($company) WITH CHECK ($company);
            CREATE POLICY tsk_kpi_fsm_read ON tasks.tsk_user_performance_daily FOR SELECT TO crm_core_owner USING ($company);
            CREATE POLICY tsk_kpi_fsm_insert ON tasks.tsk_user_performance_daily FOR INSERT TO crm_core_owner WITH CHECK ($company);
            CREATE POLICY tsk_kpi_fsm_update ON tasks.tsk_user_performance_daily FOR UPDATE TO crm_core_owner USING ($company) WITH CHECK ($company);
            SQL);

        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_tasks
                ADD COLUMN transition_account_id uuid,
                ADD COLUMN transition_actor_id uuid,
                ADD COLUMN transition_role_id uuid;

            CREATE FUNCTION tasks.capture_task_transition() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, tasks, pg_temp AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.status <> 'open' OR num_nonnulls(NEW.transition_account_id, NEW.transition_actor_id, NEW.transition_role_id) <> 0 THEN
                        RAISE EXCEPTION 'tsk_state_machine_required' USING ERRCODE = '42501';
                    END IF;
                    RETURN NEW;
                END IF;
                IF (NEW.transition_account_id, NEW.transition_actor_id, NEW.transition_role_id) IS DISTINCT FROM
                   (OLD.transition_account_id, OLD.transition_actor_id, OLD.transition_role_id) THEN
                    RAISE EXCEPTION 'tsk_state_machine_required' USING ERRCODE = '42501';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status THEN
                    IF current_user <> 'crm_core_owner' THEN
                        RAISE EXCEPTION 'tsk_state_machine_required' USING ERRCODE = '42501';
                    END IF;
                    NEW.transition_account_id := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
                    NEW.transition_actor_id := NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid;
                    NEW.transition_role_id := NULLIF(current_setting('flexcrm.active_role_id', true), '')::uuid;
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE FUNCTION tasks.verify_task_transition_publications() RETURNS trigger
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
                    SELECT FROM unnest(required_events) AS required(kind)
                    WHERE integration.has_current_crm_publication_v1(
                        NEW.transition_account_id, NEW.company_id, NEW.transition_actor_id, NEW.transition_role_id,
                        required.kind, 'tsk:task:' || NEW.id::text, NEW.version,
                        jsonb_build_object('company_id', NEW.company_id, 'task_id', NEW.id, 'assignee_id', NEW.assignee_id,
                            'from_status', OLD.status, 'status', NEW.status, 'action', action), ARRAY['comms', 'ai']
                    ) IS NOT TRUE
                ) THEN
                    RAISE EXCEPTION 'tsk_transition_events_required' USING ERRCODE = '42501';
                END IF;
                RETURN NULL;
            END;
            $$;
            REVOKE ALL ON FUNCTION tasks.capture_task_transition(), tasks.verify_task_transition_publications() FROM PUBLIC;
            DROP TRIGGER trg_tsk_tasks_status ON tasks.tsk_tasks;
            CREATE TRIGGER trg_tsk_tasks_status BEFORE INSERT OR UPDATE OF status, transition_account_id, transition_actor_id, transition_role_id
                ON tasks.tsk_tasks FOR EACH ROW EXECUTE FUNCTION tasks.capture_task_transition();
            DROP TRIGGER trg_tsk_task_transition_events ON tasks.tsk_tasks;
            CREATE CONSTRAINT TRIGGER trg_tsk_task_transition_events AFTER UPDATE ON tasks.tsk_tasks
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (OLD.status IS DISTINCT FROM NEW.status)
                EXECUTE FUNCTION tasks.verify_task_transition_publications();
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TRIGGER trg_tsk_tasks_status ON tasks.tsk_tasks;
            DROP TRIGGER trg_tsk_task_transition_events ON tasks.tsk_tasks;
            CREATE TRIGGER trg_tsk_tasks_status BEFORE INSERT OR UPDATE OF status
                ON tasks.tsk_tasks FOR EACH ROW EXECUTE FUNCTION tasks.guard_task_status();
            CREATE CONSTRAINT TRIGGER trg_tsk_task_transition_events AFTER UPDATE ON tasks.tsk_tasks
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (OLD.status IS DISTINCT FROM NEW.status)
                EXECUTE FUNCTION tasks.require_task_transition_events();
            DROP FUNCTION tasks.capture_task_transition(), tasks.verify_task_transition_publications();
            ALTER TABLE tasks.tsk_tasks DROP COLUMN transition_account_id, DROP COLUMN transition_actor_id, DROP COLUMN transition_role_id;
            DROP POLICY tsk_tasks_fsm_read ON tasks.tsk_tasks;
            DROP POLICY tsk_tasks_fsm_update ON tasks.tsk_tasks;
            DROP POLICY tsk_kpi_fsm_read ON tasks.tsk_user_performance_daily;
            DROP POLICY tsk_kpi_fsm_insert ON tasks.tsk_user_performance_daily;
            DROP POLICY tsk_kpi_fsm_update ON tasks.tsk_user_performance_daily;
            SQL);
    }
};
