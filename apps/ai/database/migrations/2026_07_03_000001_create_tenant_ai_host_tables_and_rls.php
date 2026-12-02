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
        return 'ai';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    /** @var array<string, bool> table => isAppendOnlyWorm */
    private const array TABLES = [
        'ai_agent_definitions_overlay' => false,
        'ai_agent_runs_overlay' => false,
        'ai_pii_map' => false,
        'ai_hitl_approval_overlays' => false,
        'ai_tool_policies' => false,
        'ai_taint_sessions' => false,
        'ai_tool_dedupe' => false,
        'ai_stream_events' => true,
    ];

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared("SET LOCAL search_path = pg_catalog, ai, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS ai AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA ai FROM PUBLIC;
            GRANT USAGE ON SCHEMA ai TO ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, flexcrm_archiver, flexcrm_replicator;

            CREATE TABLE ai.ai_agent_definitions_overlay (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                agent_slug varchar(64) NOT NULL,
                revision_no integer NOT NULL CHECK (revision_no > 0),
                status text NOT NULL CHECK (status IN ('draft','published','archived','killed')),
                agent_role_id uuid NOT NULL,
                pinned_core_tools jsonb NOT NULL DEFAULT '[]',
                tool_allowlist jsonb NOT NULL DEFAULT '[]',
                max_credits_per_run numeric(38,0) NOT NULL CHECK (max_credits_per_run > 0),
                egress_pii_mode text NOT NULL DEFAULT 'rf_local_only' CHECK (egress_pii_mode IN ('rf_local_only','masked_egress')),
                last_editor_identity_id uuid NOT NULL,
                publisher_identity_id uuid,
                CHECK (status <> 'published' OR (publisher_identity_id IS NOT NULL
                    AND publisher_identity_id IS DISTINCT FROM last_editor_identity_id)),
                UNIQUE (company_id, agent_slug, revision_no),
                UNIQUE (company_id, id)
            );

            CREATE TABLE ai.ai_agent_runs_overlay (
                run_id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                session_id uuid NOT NULL,
                agent_definition_id uuid NOT NULL,
                origin_surface text NOT NULL CHECK (origin_surface IN ('chatom','vaulter_office','mcp_external','api_rest')),
                initiator_actor_id uuid NOT NULL,
                initiator_identity_id uuid NOT NULL,
                active_role_id uuid NOT NULL,
                active_role_slug varchar(64),
                policy_epoch bigint NOT NULL CHECK (policy_epoch >= 0),
                tariff_epoch bigint NOT NULL CHECK (tariff_epoch >= 0),
                taint_integrity_level smallint NOT NULL DEFAULT 0 CHECK (taint_integrity_level BETWEEN 0 AND 3),
                trusted_intent_classes jsonb NOT NULL DEFAULT '[]',
                reserved_credits numeric(38,0) NOT NULL DEFAULT 0 CHECK (reserved_credits >= 0),
                captured_credits numeric(38,0) NOT NULL DEFAULT 0 CHECK (captured_credits >= 0),
                status text NOT NULL,
                traceparent varchar(55),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                UNIQUE (company_id, run_id),
                UNIQUE (company_id, session_id, run_id),
                FOREIGN KEY (company_id, agent_definition_id) REFERENCES ai.ai_agent_definitions_overlay (company_id, id)
            );
            CREATE INDEX ai_run_session ON ai.ai_agent_runs_overlay (company_id, session_id, created_at DESC);

            CREATE TABLE ai.ai_pii_map (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                scope_type text NOT NULL CHECK (scope_type IN ('session','run')),
                scope_id uuid NOT NULL,
                category text NOT NULL CHECK (category IN ('PERSON','PHONE','EMAIL','PASSPORT','SNILS','INN_FL','CARD','BANK_ACC_FL','ADDRESS')),
                slot_code varchar(16) NOT NULL,
                placeholder_key varchar(48) NOT NULL CHECK (octet_length(placeholder_key) <= 48
                    AND placeholder_key ~ '\A\[\[PII:[A-Z_]{2,16}:[a-z][0-9]{3,6}(?::[a-z]{3,5})?\]\]\Z'),
                session_blind_hmac bytea NOT NULL CHECK (octet_length(session_blind_hmac) = 32),
                subject_erasure_hmac bytea NOT NULL CHECK (octet_length(subject_erasure_hmac) = 32),
                source_entity_type text,
                source_entity_id uuid,
                ciphertext bytea NOT NULL,
                gcm_nonce bytea NOT NULL CHECK (octet_length(gcm_nonce) = 12),
                gcm_tag bytea NOT NULL CHECK (octet_length(gcm_tag) = 16),
                kms_key_version int NOT NULL CHECK (kms_key_version > 0),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                expires_at timestamptz NOT NULL,
                CHECK (expires_at > created_at AND expires_at <= created_at + interval '90 days'),
                UNIQUE (company_id, scope_type, scope_id, placeholder_key),
                UNIQUE (company_id, scope_type, scope_id, category, session_blind_hmac)
            ) WITH (autovacuum_parallel_workers=2);
            CREATE INDEX ai_pii_subject_erasure ON ai.ai_pii_map (company_id, subject_erasure_hmac);

            CREATE TABLE ai.ai_hitl_approval_overlays (
                preview_id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                run_id uuid NOT NULL,
                session_id uuid NOT NULL,
                agentools_preview_id text,
                preview_protocol text NOT NULL DEFAULT 'flexcrm' CHECK (preview_protocol IN ('flexcrm', 'agentools', 'vaulter')),
                vaulter_proposal_id uuid,
                tool_canonical_name varchar(64) NOT NULL,
                contract_hash varchar(72) NOT NULL,
                at1_idempotency_key varchar(132) NOT NULL CHECK (at1_idempotency_key ~ '\Aat1:[A-Za-z0-9_-]{8,128}\Z'),
                args_fingerprint varchar(72) NOT NULL CHECK (args_fingerprint ~ '\Asha-256:[a-f0-9]{64}\Z'),
                required_domain_capability varchar(96) NOT NULL CHECK (required_domain_capability !~ '\*'
                    AND required_domain_capability ~ '\A[a-z][a-z0-9_]*(\.[a-z0-9_]+)+\Z'),
                target_entity_type text NOT NULL,
                target_entity_id text NOT NULL,
                expected_entity_version bigint NOT NULL CHECK (expected_entity_version >= 0),
                initiator_actor_id uuid NOT NULL,
                initiator_active_role_id uuid NOT NULL,
                initiator_policy_epoch bigint NOT NULL,
                tariff_epoch bigint NOT NULL,
                approver_actor_id uuid,
                approver_active_role_id uuid,
                approver_policy_epoch bigint,
                confirmation_channel varchar(64) CHECK (confirmation_channel ~ '\A[a-z][a-z0-9._:-]{0,63}\Z'
                    AND confirmation_channel NOT IN ('model','transcript','assistant','system','unknown')),
                proof_digest char(64),
                encrypted_preview text NOT NULL,
                status text NOT NULL CHECK (status IN ('prepared_awaiting_hitl','invalidated_policy_drift',
                    'dispatching','committed','failed_terminal')),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                expires_at timestamptz NOT NULL,
                CHECK (expires_at > created_at AND expires_at <= created_at + interval '300 seconds'),
                CHECK (preview_protocol = 'flexcrm' OR (preview_protocol = 'agentools' AND agentools_preview_id IS NOT NULL)
                    OR (preview_protocol = 'vaulter' AND vaulter_proposal_id IS NOT NULL)),
                UNIQUE (company_id, at1_idempotency_key),
                FOREIGN KEY (company_id, session_id, run_id) REFERENCES ai.ai_agent_runs_overlay (company_id, session_id, run_id)
            );
            CREATE INDEX ai_hitl_pending_initiator ON ai.ai_hitl_approval_overlays (company_id, initiator_actor_id, run_id)
                WHERE status = 'prepared_awaiting_hitl';

            CREATE TABLE ai.ai_tool_policies (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                tool_canonical_name varchar(64) NOT NULL,
                contract_hash varchar(72) NOT NULL,
                pinned_schema_sha256 char(64) CHECK (pinned_schema_sha256 ~ '\A[a-f0-9]{64}\Z'),
                risk_class text NOT NULL CHECK (risk_class IN ('read','compute_metered','mutate_reversible','mutate_irreversible','external_egress')),
                is_quarantined boolean NOT NULL DEFAULT false,
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                UNIQUE (company_id, tool_canonical_name)
            );

            CREATE TABLE ai.ai_taint_sessions (
                session_id uuid PRIMARY KEY,
                company_id uuid NOT NULL,
                max_taint_level smallint NOT NULL CHECK (max_taint_level BETWEEN 0 AND 3),
                trusted_intent_classes jsonb NOT NULL DEFAULT '[]',
                fenced_at timestamptz,
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.now()
            );
            CREATE INDEX ai_taint_sessions_company_idx ON ai.ai_taint_sessions (company_id, session_id);

            CREATE TABLE ai.ai_tool_dedupe (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                at1_idempotency_key varchar(132) NOT NULL CHECK (at1_idempotency_key ~ '\Aat1:[A-Za-z0-9_-]{8,128}\Z'),
                args_fingerprint varchar(72) NOT NULL CHECK (args_fingerprint ~ '\Asha-256:[a-f0-9]{64}\Z'),
                http_status smallint NOT NULL CHECK (http_status BETWEEN 200 AND 599),
                response_json jsonb NOT NULL,
                expires_at timestamptz NOT NULL,
                UNIQUE (company_id, at1_idempotency_key)
            );

            CREATE SEQUENCE ai.ai_stream_events_cursor AS bigint;
            CREATE TABLE ai.ai_stream_events (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                session_id uuid NOT NULL,
                run_id uuid NOT NULL,
                seq_id bigint NOT NULL DEFAULT pg_catalog.nextval('ai.ai_stream_events_cursor') CHECK (seq_id > 0),
                event_type text NOT NULL,
                payload jsonb NOT NULL,
                expires_at timestamptz NOT NULL DEFAULT pg_catalog.now() + interval '7 days',
                UNIQUE (company_id, session_id, seq_id),
                FOREIGN KEY (company_id, session_id, run_id) REFERENCES ai.ai_agent_runs_overlay (company_id, session_id, run_id)
            );
            SQL);

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            SQL;

        foreach (self::TABLES as $table => $isWorm) {
            $builder = $rls->forTable($table)
                ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
                ->withMaintenanceRole('ai_gateway_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->allowDelete(false)
                ->withCustomPredicates(
                    select: $scope,
                    insert: $scope,
                    updateUsing: $scope,
                    updateCheck: $scope,
                    delete: $scope,
                );
            if ($isWorm) {
                $builder = $builder->appendOnlyWorm();
            }
            $builder->applyToTable();
            $db->unprepared("GRANT SELECT ON TABLE ai.{$table} TO flexcrm_archiver, flexcrm_replicator;");
        }

        $db->unprepared('GRANT USAGE ON SEQUENCE ai.ai_stream_events_cursor TO ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance;');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared("SET LOCAL search_path = pg_catalog, ai, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        foreach (array_reverse(array_keys(self::TABLES)) as $table) {
            $db->unprepared('DROP TABLE IF EXISTS ai.'.$table);
        }
        $db->unprepared('DROP SEQUENCE IF EXISTS ai.ai_stream_events_cursor;');
    }
};
