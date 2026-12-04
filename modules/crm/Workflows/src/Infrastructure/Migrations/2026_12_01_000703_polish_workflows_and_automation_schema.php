<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    private const array WORKFLOW_TABLES = [
        'definitions' => ['delete' => false, 'accountScoped' => false],
        'definition_versions' => ['delete' => false, 'accountScoped' => false],
        'executions' => ['delete' => false, 'accountScoped' => false],
        'step_tokens' => ['delete' => false, 'accountScoped' => false],
        'approval_ballots' => ['delete' => false, 'accountScoped' => false],
        'ooo_delegations' => ['delete' => true, 'accountScoped' => false],
        'sod_policies' => ['delete' => true, 'accountScoped' => false],
        'automation_rules' => ['delete' => true, 'accountScoped' => true],
        'automation_runs' => ['delete' => false, 'accountScoped' => true],
        'automation_step_logs' => ['delete' => false, 'accountScoped' => true],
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
        return 'workflows';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS workflows AUTHORIZATION crm_core_owner;

            CREATE TABLE IF NOT EXISTS workflows.definitions (
                id             uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id     uuid        NOT NULL,
                code           text        NOT NULL,
                title          text        NOT NULL,
                entity_type    text        COLLATE "C" NOT NULL,
                active_version integer     NOT NULL DEFAULT 1,
                status         text        NOT NULL DEFAULT 'active' CHECK (status IN ('draft', 'active', 'archived')),
                created_at     timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at     timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, code)
            );

            DO $$
            BEGIN
                IF pg_catalog.to_regclass('workflows.definitions') IS NOT NULL THEN
                    ALTER TABLE workflows.definitions
                        ADD COLUMN IF NOT EXISTS code text NULL,
                        ADD COLUMN IF NOT EXISTS title text NULL,
                        ADD COLUMN IF NOT EXISTS entity_type text NULL,
                        ADD COLUMN IF NOT EXISTS active_version integer NOT NULL DEFAULT 1,
                        ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active',
                        ADD COLUMN IF NOT EXISTS created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                        ADD COLUMN IF NOT EXISTS updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp();
                END IF;
            END $$;

            CREATE TABLE IF NOT EXISTS workflows.definition_versions (
                id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id        uuid        NOT NULL,
                definition_id     uuid        NOT NULL REFERENCES workflows.definitions(id) ON DELETE CASCADE,
                version_no        integer     NOT NULL CHECK (version_no >= 1),
                status            text        NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'published', 'retired')),
                runtime_backend   text        NOT NULL DEFAULT 'pg_dag' CHECK (runtime_backend IN ('pg_dag', 'temporal')),
                graph_json        jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{"nodes":[],"edges":[]}'::jsonb,
                graph_hash        text        NOT NULL,
                max_rework_rounds integer     NOT NULL DEFAULT 10 CHECK (max_rework_rounds BETWEEN 1 AND 25),
                published_by      uuid        NULL,
                published_at      timestamptz NULL,
                created_at        timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, definition_id, version_no)
            );

            CREATE TABLE IF NOT EXISTS workflows.executions (
                id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id         uuid        NOT NULL,
                definition_id      uuid        NOT NULL REFERENCES workflows.definitions(id) ON DELETE RESTRICT,
                definition_version integer     NOT NULL,
                entity_type        text        COLLATE "C" NOT NULL,
                entity_id          uuid        NOT NULL,
                requester_user_id  uuid        NOT NULL,
                runtime_backend    text        NOT NULL DEFAULT 'pg_dag' CHECK (runtime_backend IN ('pg_dag', 'temporal')),
                external_run_id    text        NULL,
                state              text        NOT NULL CHECK (state IN ('running', 'waiting_approval', 'completed', 'rejected', 'cancelled', 'failed')),
                causation_depth    smallint    NOT NULL DEFAULT 0 CHECK (causation_depth BETWEEN 0 AND 8),
                correlation_id     uuid        NULL,
                context_json       jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
                started_at         timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                finished_at        timestamptz NULL
            );
            CREATE INDEX IF NOT EXISTS idx_wf_executions_company_entity
                ON workflows.executions (company_id, entity_type, entity_id, state);

            CREATE TABLE IF NOT EXISTS workflows.step_tokens (
                id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id       uuid        NOT NULL,
                execution_id     uuid        NOT NULL REFERENCES workflows.executions(id) ON DELETE CASCADE,
                parent_token_id  uuid        NULL,
                node_id          text        NOT NULL,
                node_type        text        NOT NULL,
                status           text        NOT NULL CHECK (status IN ('active', 'waiting', 'waiting_join', 'joined', 'completed', 'cancelled')),
                arrived_branches integer     NOT NULL DEFAULT 0 CHECK (arrived_branches >= 0),
                expected_branches integer    NOT NULL DEFAULT 0 CHECK (expected_branches >= arrived_branches),
                fencing_token    bigint      NOT NULL DEFAULT 1 CHECK (fencing_token >= 1),
                lease_expires_at timestamptz NULL,
                created_at       timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at       timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX IF NOT EXISTS idx_wf_step_tokens_active
                ON workflows.step_tokens (company_id, execution_id, id)
                WHERE status = 'active';

            CREATE TABLE IF NOT EXISTS workflows.approval_ballots (
                id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id        uuid        NOT NULL,
                execution_id      uuid        NOT NULL REFERENCES workflows.executions(id) ON DELETE CASCADE,
                step_key          text        NOT NULL,
                requester_user_id uuid        NOT NULL,
                approver_user_id  uuid        NOT NULL,
                delegated_from_id uuid        NULL,
                weight            smallint    NOT NULL DEFAULT 1 CHECK (weight >= 1),
                decision          text        NULL CHECK (decision IN ('approved', 'rejected', 'abstained')),
                comment           text        NULL,
                decided_at        timestamptz NULL,
                CONSTRAINT chk_wf_sod_no_self_approve CHECK (approver_user_id <> requester_user_id),
                UNIQUE (execution_id, step_key, approver_user_id)
            );
            CREATE INDEX IF NOT EXISTS idx_wf_approval_ballots_pending
                ON workflows.approval_ballots (company_id, approver_user_id, execution_id)
                WHERE decision IS NULL;

            CREATE TABLE IF NOT EXISTS workflows.ooo_delegations (
                id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id       uuid        NOT NULL,
                delegator_user_id uuid       NOT NULL,
                delegate_user_id uuid        NOT NULL,
                starts_at        timestamptz NOT NULL,
                ends_at          timestamptz NOT NULL,
                is_active        boolean     NOT NULL DEFAULT true,
                reason           text        NULL,
                created_at       timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CONSTRAINT chk_wf_ooo_no_self_delegate CHECK (delegator_user_id <> delegate_user_id),
                CONSTRAINT chk_wf_ooo_valid_window CHECK (ends_at > starts_at)
            );
            CREATE INDEX IF NOT EXISTS idx_wf_ooo_delegations_active
                ON workflows.ooo_delegations (company_id, delegator_user_id, starts_at, ends_at)
                WHERE is_active = true;

            CREATE TABLE IF NOT EXISTS workflows.sod_policies (
                id                     uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id             uuid        NOT NULL,
                policy_code            text        NOT NULL,
                forbid_self_approval   boolean     NOT NULL DEFAULT true,
                expand_ooo_chain       boolean     NOT NULL DEFAULT true,
                max_ooo_chain_depth    smallint    NOT NULL DEFAULT 3 CHECK (max_ooo_chain_depth BETWEEN 1 AND 8),
                is_enforced            boolean     NOT NULL DEFAULT true,
                created_at             timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, policy_code)
            );

            CREATE TABLE IF NOT EXISTS workflows.automation_rules (
                id                     uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id             uuid        NOT NULL,
                company_id             uuid        NOT NULL,
                name                   text        NOT NULL CHECK (char_length(name) BETWEEN 1 AND 200),
                entity_type            text        COLLATE "C" NOT NULL CHECK (entity_type ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$'),
                board_id               uuid        NULL,
                stage_id               uuid        NULL,
                priority               integer     NOT NULL DEFAULT 100 CHECK (priority BETWEEN 0 AND 10000),
                rule_kind              text        NOT NULL CHECK (rule_kind IN ('stage_trigger', 'stage_robots')),
                trigger_event          text        NOT NULL CHECK (trigger_event IN (
                    'stage_entered', 'field_changed', 'entity_created', 'inbound_message', 'payment_received',
                    'document_signed', 'form_submitted', 'schedule_before_deadline', 'deadline_overdue',
                    'external_webhook', 'vertical_event', 'workflow_completed'
                )),
                watched_fields         text[]      NOT NULL DEFAULT '{}',
                conditions_ast         jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{"op":"always_true"}'::jsonb,
                recheck_after_delay    boolean     NOT NULL DEFAULT true,
                abort_on_stage_exit    boolean     NOT NULL DEFAULT true,
                reentry_policy         text        NOT NULL DEFAULT 'once_per_correlation'
                    CHECK (reentry_policy IN ('once_per_correlation', 'once_per_stage_visit', 'once_per_entity_ever')),
                delay_spec             jsonb       NOT NULL DEFAULT '{"mode":"immediate"}'::jsonb,
                actions_spec           jsonb       COMPRESSION lz4 NOT NULL DEFAULT '[]'::jsonb,
                max_ai_credits_per_run integer     NOT NULL DEFAULT 0 CHECK (max_ai_credits_per_run >= 0),
                daily_ai_credit_cap    integer     NOT NULL DEFAULT 0 CHECK (daily_ai_credit_cap >= 0),
                failure_threshold      smallint    NOT NULL DEFAULT 10 CHECK (failure_threshold BETWEEN 1 AND 100),
                consecutive_failures   smallint    NOT NULL DEFAULT 0 CHECK (consecutive_failures >= 0),
                status                 text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'paused', 'circuit_open', 'app_suspended')),
                installed_by_app_id    uuid        NULL,
                blueprint_hash         char(64)    NULL,
                created_by_user_id     uuid        NOT NULL,
                created_at             timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at             timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX IF NOT EXISTS idx_auto_rules_dispatch
                ON workflows.automation_rules (company_id, entity_type, trigger_event, board_id, stage_id, priority)
                WHERE status = 'active';

            CREATE TABLE IF NOT EXISTS workflows.automation_runs (
                id                   uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id           uuid        NOT NULL,
                company_id           uuid        NOT NULL,
                rule_id              uuid        NOT NULL REFERENCES workflows.automation_rules(id) ON DELETE CASCADE,
                entity_ref           text        COLLATE "C" NOT NULL CHECK (entity_ref ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*:[0-9a-fA-F-]{36}$'),
                board_id             uuid        NULL,
                stage_id_at_start    uuid        NULL,
                stage_transition_id  uuid        NULL,
                correlation_id       uuid        NOT NULL,
                causation_id         uuid        NOT NULL,
                causation_depth      smallint    NOT NULL CHECK (causation_depth BETWEEN 0 AND 8),
                idempotency_key      text        NOT NULL,
                status               text        NOT NULL CHECK (status IN (
                    'queued', 'waiting_wakeup', 'waiting_hitl', 'waiting_callback', 'running', 'succeeded',
                    'partial_failure', 'failed', 'cancelled_stage_exit', 'cancelled_condition_drift',
                    'halted_loop', 'halted_max_depth', 'throttled_quota'
                )),
                current_step_idx     smallint    NOT NULL DEFAULT 0 CHECK (current_step_idx >= 0),
                wakeup_id            uuid        NULL,
                hitl_token_id        uuid        NULL,
                callback_secret_hash bytea       NULL,
                ai_credits_reserved  integer     NOT NULL DEFAULT 0,
                ai_credits_consumed  integer     NOT NULL DEFAULT 0,
                trigger_snapshot     jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
                step_outputs         jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
                started_at           timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                finished_at          timestamptz NULL
            );

            DROP INDEX IF EXISTS workflows.uq_auto_runs_stage_transition;
            DROP INDEX IF EXISTS workflows.uq_auto_runs_idempotency;
            DROP INDEX IF EXISTS workflows.uq_auto_runs_correlation_antiloop;

            CREATE UNIQUE INDEX uq_auto_runs_stage_transition
                ON workflows.automation_runs (account_id, rule_id, entity_ref, stage_transition_id)
                WHERE stage_transition_id IS NOT NULL;
            CREATE UNIQUE INDEX uq_auto_runs_idempotency
                ON workflows.automation_runs (account_id, rule_id, entity_ref, idempotency_key);
            CREATE UNIQUE INDEX uq_auto_runs_correlation_antiloop
                ON workflows.automation_runs (account_id, correlation_id, rule_id, entity_ref);
            CREATE INDEX IF NOT EXISTS idx_auto_runs_active_waits
                ON workflows.automation_runs (company_id, status, wakeup_id)
                WHERE status IN ('waiting_wakeup', 'waiting_hitl', 'waiting_callback');

            CREATE TABLE IF NOT EXISTS workflows.automation_step_logs (
                id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id      uuid        NOT NULL,
                company_id      uuid        NOT NULL,
                run_id          uuid        NOT NULL REFERENCES workflows.automation_runs(id) ON DELETE CASCADE,
                step_idx        smallint    NOT NULL CHECK (step_idx >= 0),
                robot_code      text        NOT NULL,
                provider_app_id uuid        NULL,
                status          text        NOT NULL CHECK (status IN (
                    'succeeded', 'failed', 'skipped_condition', 'skipped_budget_exceeded',
                    'waiting_hitl', 'waiting_callback', 'rejected_by_hitl', 'revoked_app'
                )),
                attempt         smallint    NOT NULL DEFAULT 1 CHECK (attempt >= 1),
                duration_ms     integer     NOT NULL DEFAULT 0 CHECK (duration_ms >= 0),
                eval_trace      jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
                input_snapshot  jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
                output_snapshot jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
                error_code      text        NULL,
                error_detail    text        NULL,
                created_at      timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, run_id, step_idx, attempt)
            );
            SQL);

        $accountExpr = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id');
        $companyExpr = RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.active_company_id', 'flexcrm.company_id');
        $visibleExpr = RlsPolicyBuilder::gucUuidArrayExpr('flexcrm.visible_company_ids');

        foreach (self::WORKFLOW_TABLES as $table => $cfg) {
            foreach (['select', 'insert', 'update', 'delete', 'maint', 'system'] as $suffix) {
                $db->statement(sprintf('DROP POLICY IF EXISTS "%s_%s" ON "workflows"."%s"', $table, $suffix, $table));
                $db->statement(sprintf('DROP POLICY IF EXISTS "p_%s_%s" ON "workflows"."%s"', $table, $suffix, $table));
            }

            $readScope = $cfg['accountScoped']
                ? "{$accountExpr} IS NOT NULL AND account_id = {$accountExpr} AND company_id = ANY ({$visibleExpr})"
                : "{$accountExpr} IS NOT NULL AND company_id = ANY ({$visibleExpr})";
            $writeScope = $cfg['accountScoped']
                ? "{$accountExpr} IS NOT NULL AND account_id = {$accountExpr} AND company_id = {$companyExpr} AND company_id = ANY ({$visibleExpr})"
                : "{$accountExpr} IS NOT NULL AND company_id = {$companyExpr} AND company_id = ANY ({$visibleExpr})";

            $rls->forTable($table)
                ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
                ->withMaintenanceRole('crm_core_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->allowDelete($cfg['delete'])
                ->withCustomPredicates(
                    select: $readScope,
                    insert: $writeScope,
                    updateUsing: $writeScope,
                    updateCheck: $writeScope,
                    delete: $writeScope,
                )
                ->applyToTable();

            $db->unprepared("GRANT SELECT ON TABLE workflows.{$table} TO flexcrm_archiver, flexcrm_replicator;");
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS
                workflows.automation_step_logs,
                workflows.automation_runs,
                workflows.automation_rules,
                workflows.sod_policies,
                workflows.ooo_delegations,
                workflows.approval_ballots,
                workflows.step_tokens,
                workflows.executions,
                workflows.definition_versions;
            SQL);
    }
};
