<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'crm'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function ownerRole(): string { return 'crm_core_owner'; }
    protected function targetSchema(): string { return 'workflows'; }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]{16,32}|acc_[0-9a-f]{16}_sim_[0-9a-f]{8}|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE workflows.signing_attempts (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                party_id uuid NOT NULL,
                profile_id uuid NOT NULL,
                provider_scope_key text NOT NULL,
                provider_operation_ref text CHECK (length(provider_operation_ref) BETWEEN 1 AND 256),
                sent_at timestamptz,
                process_due_at timestamptz NOT NULL CHECK (isfinite(process_due_at)),
                provider_expires_at timestamptz NOT NULL CHECK (isfinite(provider_expires_at)),
                evidence_id uuid,
                state text NOT NULL DEFAULT 'intent' CHECK (state IN ('intent','sent','uncertain','verifying','confirmed','refused','expired','cancelled','conflict')),
                operation_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, operation_id),
                UNIQUE (company_id, provider_scope_key, provider_operation_ref),
                FOREIGN KEY (company_id, party_id) REFERENCES workflows.signing_parties(company_id, id),
                FOREIGN KEY (company_id, profile_id, provider_scope_key) REFERENCES workflows.signing_profiles(company_id, id, provider_scope_key),
                CHECK (state <> 'confirmed' OR evidence_id IS NOT NULL)
            );
            CREATE UNIQUE INDEX signing_attempts_one_open ON workflows.signing_attempts (company_id, party_id)
                WHERE state IN ('intent','sent','uncertain','verifying','conflict');
            CREATE INDEX signing_attempts_reconcile_idx ON workflows.signing_attempts (company_id, state, provider_expires_at, id);
            CREATE INDEX signing_attempts_party_idx ON workflows.signing_attempts (company_id, party_id, created_at DESC, id DESC);

            -- Row-Level Security and least-privilege grants for signing_attempts
            ALTER TABLE workflows.signing_attempts ENABLE ROW LEVEL SECURITY;
            ALTER TABLE workflows.signing_attempts FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON workflows.signing_attempts FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT, UPDATE ON workflows.signing_attempts TO crm_core_worker;
            GRANT SELECT ON workflows.signing_attempts TO crm_core_runtime;
            GRANT INSERT (company_id, id, party_id, profile_id, provider_scope_key, process_due_at, provider_expires_at, operation_id)
                ON workflows.signing_attempts TO crm_core_runtime;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON workflows.signing_attempts TO crm_core_maintenance;

            CREATE POLICY local_select ON workflows.signing_attempts
                FOR SELECT TO crm_core_worker USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY local_insert ON workflows.signing_attempts
                FOR INSERT TO crm_core_worker WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY local_update ON workflows.signing_attempts
                FOR UPDATE TO crm_core_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                )
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY http_read ON workflows.signing_attempts
                FOR SELECT TO crm_core_runtime USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                );
            CREATE POLICY http_insert ON workflows.signing_attempts
                FOR INSERT TO crm_core_runtime WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND state = 'intent'
                    AND version = 1
                    AND provider_operation_ref IS NULL
                    AND sent_at IS NULL
                    AND evidence_id IS NULL
                );
            CREATE POLICY signing_attempts_system_select ON workflows.signing_attempts
                AS PERMISSIVE FOR SELECT TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY signing_attempts_system_insert ON workflows.signing_attempts
                AS PERMISSIVE FOR INSERT TO crm_core_maintenance
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY signing_attempts_system_update ON workflows.signing_attempts
                AS PERMISSIVE FOR UPDATE TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY signing_attempts_system_delete ON workflows.signing_attempts
                AS PERMISSIVE FOR DELETE TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
        SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Expand-only migration: rollback retains workflows.signing_attempts for N-1 safety.
    }
};
