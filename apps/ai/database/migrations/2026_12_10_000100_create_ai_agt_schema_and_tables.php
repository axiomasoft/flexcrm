<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'ai';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'ai_gateway_owner';
    }

    protected function targetSchema(): string
    {
        return 'ai_agt';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared("SET LOCAL search_path = pg_catalog, ai_agt, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS ai_agt AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA ai_agt FROM PUBLIC;
            GRANT USAGE ON SCHEMA ai_agt TO ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, flexcrm_archiver, flexcrm_replicator;

            -- 1. Host-managed asynchronous agent runs (POST /v1/runs + AgentRunLoopService)
            CREATE TABLE IF NOT EXISTS ai_agt.agent_runs (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                actor_id uuid NOT NULL,
                active_role_id uuid NOT NULL,
                host_scope_hash char(64) NOT NULL,
                thread_id uuid NOT NULL,
                prompt text NOT NULL DEFAULT '',
                status text NOT NULL DEFAULT 'accepted'
                    CHECK (status IN ('accepted', 'running', 'waiting_confirmation', 'completed', 'cancelled', 'failed', 'max_steps_exceeded')),
                current_step smallint NOT NULL DEFAULT 0 CHECK (current_step >= 0 AND current_step <= 12),
                max_steps smallint NOT NULL DEFAULT 12 CHECK (max_steps >= 1 AND max_steps <= 12),
                reverb_channel text NOT NULL,
                terminal_code text,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX IF NOT EXISTS agent_runs_company_status_idx
                ON ai_agt.agent_runs (company_id, status, created_at DESC);

            -- 2. Per-step execution audit within max_steps_per_run = 12
            CREATE TABLE IF NOT EXISTS ai_agt.agent_run_steps (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                run_id uuid NOT NULL REFERENCES ai_agt.agent_runs (id) ON DELETE RESTRICT,
                step_number smallint NOT NULL CHECK (step_number >= 1 AND step_number <= 12),
                step_kind text NOT NULL CHECK (step_kind IN ('model_turn', 'tool_call', 'confirmation_wait', 'final')),
                tool_name varchar(64),
                dispatch_id uuid,
                status text NOT NULL,
                payload_sha256 char(64) NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, run_id, step_number)
            );
            CREATE INDEX IF NOT EXISTS agent_run_steps_run_idx
                ON ai_agt.agent_run_steps (company_id, run_id, step_number);

            -- 3. Unified 2-phase server-side HITL ConfirmationGate (TTL <= 300s, at1: JCS SHA-256)
            CREATE TABLE IF NOT EXISTS ai_agt.confirmation_gates (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                run_id uuid REFERENCES ai_agt.agent_runs (id) ON DELETE RESTRICT,
                requester_actor_id uuid NOT NULL,
                requester_role_id uuid NOT NULL,
                tool_name varchar(64) NOT NULL,
                operation_id varchar(128) NOT NULL,
                owner_cell varchar(32) NOT NULL,
                args jsonb NOT NULL DEFAULT '{}'::jsonb,
                entity_id text,
                expected_entity_version bigint,
                payload_jcs_hash varchar(80) NOT NULL CHECK (payload_jcs_hash ~ '^at1:[0-9a-f]{64}$'),
                host_scope_hash char(64) NOT NULL,
                confirmation_mode text NOT NULL CHECK (confirmation_mode IN ('required', 'always_two_phase')),
                four_eyes_required boolean NOT NULL DEFAULT false,
                required_tariff_slot text,
                required_tariff_feature text,
                required_app_seat text,
                required_permissions jsonb NOT NULL DEFAULT '[]'::jsonb,
                epochs_at_create jsonb NOT NULL DEFAULT '{}'::jsonb,
                taint_escalated boolean NOT NULL DEFAULT false,
                diff_preview jsonb NOT NULL DEFAULT '{}'::jsonb,
                status text NOT NULL DEFAULT 'pending'
                    CHECK (status IN ('pending', 'approved', 'rejected', 'expired', 'version_drift_recreate_required', 'invalidated_epoch_drift')),
                approver_actor_id uuid,
                journal_entry_id uuid,
                rejection_reason text,
                ttl_seconds integer NOT NULL CHECK (ttl_seconds >= 1 AND ttl_seconds <= 300),
                ttl_expires_at timestamptz NOT NULL,
                outcome jsonb,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX IF NOT EXISTS confirmation_gates_company_status_idx
                ON ai_agt.confirmation_gates (company_id, status, ttl_expires_at);
            CREATE INDEX IF NOT EXISTS confirmation_gates_scope_hash_idx
                ON ai_agt.confirmation_gates (company_id, host_scope_hash)
                WHERE status = 'pending';

            -- 4. 24-hour (86400s) at1: idempotency lock table (released strictly on 409 crm.occ_version_drift)
            CREATE TABLE IF NOT EXISTS ai_agt.confirmation_idempotency_locks (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                idempotency_key varchar(80) NOT NULL CHECK (idempotency_key ~ '^at1:[0-9a-f]{64}$'),
                gate_id uuid NOT NULL REFERENCES ai_agt.confirmation_gates (id) ON DELETE RESTRICT,
                locked_until timestamptz NOT NULL,
                released_at timestamptz,
                release_reason text,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE UNIQUE INDEX IF NOT EXISTS confirmation_idempotency_locks_active_uidx
                ON ai_agt.confirmation_idempotency_locks (company_id, idempotency_key)
                WHERE released_at IS NULL;

            -- 5. Append-only WORM ActionJournal for 2-phase HITL decisions (RLS: SELECT + INSERT only)
            CREATE TABLE IF NOT EXISTS ai_agt.action_journal (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                gate_id uuid NOT NULL REFERENCES ai_agt.confirmation_gates (id) ON DELETE RESTRICT,
                requester_actor_id uuid NOT NULL,
                approver_actor_id uuid NOT NULL,
                approver_role_id uuid NOT NULL,
                tool_name varchar(64) NOT NULL,
                payload_jcs_hash varchar(80) NOT NULL CHECK (payload_jcs_hash ~ '^at1:[0-9a-f]{64}$'),
                decision text NOT NULL CHECK (decision IN ('approved', 'rejected')),
                taint_escalated boolean NOT NULL DEFAULT false,
                explicit_taint_ack boolean NOT NULL DEFAULT false,
                outcome jsonb NOT NULL DEFAULT '{}'::jsonb,
                prev_hash char(64),
                entry_hash char(64) NOT NULL,
                recorded_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX IF NOT EXISTS action_journal_company_gate_idx
                ON ai_agt.action_journal (company_id, gate_id, recorded_at ASC);

            -- 6. Local AgenTools platform-chatom AST citations (agentools.ai-citation)
            CREATE TABLE IF NOT EXISTS ai_agt.chatom_ast_citations (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                run_id uuid NOT NULL REFERENCES ai_agt.agent_runs (id) ON DELETE RESTRICT,
                thread_id uuid NOT NULL,
                message_id uuid,
                instance_id varchar(96) NOT NULL,
                block_type varchar(64) NOT NULL CHECK (block_type = 'agentools.ai-citation'),
                source_ref jsonb NOT NULL,
                source_revision integer NOT NULL DEFAULT 1,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX IF NOT EXISTS chatom_ast_citations_run_idx
                ON ai_agt.chatom_ast_citations (company_id, run_id, thread_id);

            -- 7. Local AgenTools platform-chatom AST artifact refs (artifact-ref)
            CREATE TABLE IF NOT EXISTS ai_agt.chatom_ast_artifact_refs (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                run_id uuid NOT NULL REFERENCES ai_agt.agent_runs (id) ON DELETE RESTRICT,
                thread_id uuid NOT NULL,
                message_id uuid,
                instance_id varchar(96) NOT NULL,
                block_type varchar(64) NOT NULL CHECK (block_type IN ('artifact-ref', 'agentools.artifact-ref')),
                artifact_ref jsonb NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX IF NOT EXISTS chatom_ast_artifact_refs_run_idx
                ON ai_agt.chatom_ast_artifact_refs (company_id, run_id, thread_id);

            -- 8. Local AgenTools platform-chatom AST action refs + Wire delivery tracking (action-ref)
            CREATE TABLE IF NOT EXISTS ai_agt.chatom_ast_action_refs (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                run_id uuid NOT NULL REFERENCES ai_agt.agent_runs (id) ON DELETE RESTRICT,
                thread_id uuid NOT NULL,
                message_id uuid,
                instance_id varchar(96) NOT NULL,
                block_type varchar(64) NOT NULL CHECK (block_type IN ('action-ref', 'agentools.action-ref')),
                action_ref jsonb NOT NULL,
                wire_delivery_status text NOT NULL DEFAULT 'pending'
                    CHECK (wire_delivery_status IN ('pending', 'delivered', 'failed')),
                wire_delivery_idempotency_key varchar(128),
                delivered_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX IF NOT EXISTS chatom_ast_action_refs_run_idx
                ON ai_agt.chatom_ast_action_refs (company_id, run_id, thread_id);
            SQL);

        // Strictly uncorrelated InitPlan predicate on flexcrm.active_company_id (`S08`)
        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
            SQL;

        $tables = [
            'agent_runs' => ['prefix' => 'agt_runs', 'worm' => false, 'allow_delete' => false],
            'agent_run_steps' => ['prefix' => 'agt_steps', 'worm' => false, 'allow_delete' => false],
            'confirmation_gates' => ['prefix' => 'agt_gates', 'worm' => false, 'allow_delete' => false],
            'confirmation_idempotency_locks' => ['prefix' => 'agt_idemp', 'worm' => false, 'allow_delete' => false],
            'action_journal' => ['prefix' => 'agt_journal', 'worm' => true, 'allow_delete' => false],
            'chatom_ast_citations' => ['prefix' => 'agt_cite', 'worm' => false, 'allow_delete' => false],
            'chatom_ast_artifact_refs' => ['prefix' => 'agt_art', 'worm' => false, 'allow_delete' => false],
            'chatom_ast_action_refs' => ['prefix' => 'agt_act', 'worm' => false, 'allow_delete' => false],
        ];

        foreach ($tables as $tableName => $spec) {
            $prefix = $spec['prefix'];
            foreach (['select', 'insert', 'update', 'delete', 'maint'] as $suffix) {
                $db->unprepared(sprintf(
                    'DROP POLICY IF EXISTS "%s_%s" ON "ai_agt"."%s";',
                    $prefix,
                    $suffix,
                    $tableName,
                ));
            }

            $builder = $rls->forTable($tableName, $prefix)
                ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
                ->withMaintenanceRole('ai_gateway_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->allowDelete($spec['allow_delete'])
                ->withCustomPredicates(
                    select: $scope,
                    insert: $scope,
                    updateUsing: $scope,
                    updateCheck: $scope,
                    delete: $scope,
                );

            if ($spec['worm']) {
                $builder = $builder->appendOnlyWorm();
            }

            $builder->applyToTable();
            $db->unprepared(sprintf(
                'GRANT SELECT ON TABLE "ai_agt"."%s" TO flexcrm_archiver, flexcrm_replicator;',
                $tableName,
            ));
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared("SET LOCAL search_path = pg_catalog, ai_agt, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS ai_agt.chatom_ast_action_refs;
            DROP TABLE IF EXISTS ai_agt.chatom_ast_artifact_refs;
            DROP TABLE IF EXISTS ai_agt.chatom_ast_citations;
            DROP TABLE IF EXISTS ai_agt.action_journal;
            DROP TABLE IF EXISTS ai_agt.confirmation_idempotency_locks;
            DROP TABLE IF EXISTS ai_agt.confirmation_gates;
            DROP TABLE IF EXISTS ai_agt.agent_run_steps;
            DROP TABLE IF EXISTS ai_agt.agent_runs;
            SQL);
    }
};
