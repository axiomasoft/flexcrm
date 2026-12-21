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
            CREATE TABLE workflows.personnel_batches (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                author_id uuid NOT NULL,
                org_ref uuid NOT NULL,
                template_revision_id uuid NOT NULL,
                initiated_by text NOT NULL CHECK (initiated_by IN ('company','employee')),
                snapshot_ref uuid NOT NULL,
                audience_digest bytea NOT NULL CHECK (octet_length(audience_digest) = 32),
                due_at timestamptz,
                operation_id uuid NOT NULL,
                stopped_at timestamptz,
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, operation_id)
            );
            CREATE INDEX personnel_batches_author_idx
                ON workflows.personnel_batches (company_id, author_id, created_at DESC, id DESC);

            CREATE TABLE workflows.personnel_cases (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                batch_id uuid,
                employee_id uuid NOT NULL,
                instance_id uuid,
                draft_ref uuid,
                subject_type text GENERATED ALWAYS AS ('personnel_case'::text) STORED,
                current_envelope_id uuid,
                state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft','prepared','approval','signing','complete','refused','cancelled')),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, batch_id, employee_id),
                UNIQUE (company_id, instance_id),
                FOREIGN KEY (company_id, batch_id) REFERENCES workflows.personnel_batches(company_id, id),
                FOREIGN KEY (company_id, instance_id) REFERENCES workflows.instances(company_id, id),
                FOREIGN KEY (company_id, instance_id, subject_type, id, current_envelope_id)
                    REFERENCES workflows.signing_envelopes(company_id, instance_id, subject_type, subject_id, id),
                CHECK ((batch_id IS NULL) = (instance_id IS NULL)),
                CHECK (state <> 'draft' OR (batch_id IS NULL AND draft_ref IS NOT NULL)),
                CHECK (state IN ('draft','cancelled') OR (batch_id IS NOT NULL AND instance_id IS NOT NULL)),
                CHECK (instance_id IS NOT NULL OR current_envelope_id IS NULL),
                CHECK (state NOT IN ('signing','complete') OR current_envelope_id IS NOT NULL)
            );
            CREATE INDEX personnel_cases_employee_idx
                ON workflows.personnel_cases (company_id, employee_id, state, created_at DESC, id DESC);

            -- Row-Level Security and least-privilege grants for workflows.personnel_batches
            ALTER TABLE workflows.personnel_batches ENABLE ROW LEVEL SECURITY;
            ALTER TABLE workflows.personnel_batches FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON workflows.personnel_batches FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT, UPDATE ON workflows.personnel_batches TO crm_core_worker;
            GRANT SELECT ON workflows.personnel_batches TO crm_core_runtime;
            GRANT INSERT (company_id, id, author_id, org_ref, template_revision_id, initiated_by, snapshot_ref, audience_digest, due_at, operation_id)
                ON workflows.personnel_batches TO crm_core_runtime;
            GRANT UPDATE (stopped_at, version, updated_at)
                ON workflows.personnel_batches TO crm_core_runtime;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON workflows.personnel_batches TO crm_core_maintenance;

            CREATE POLICY local_select ON workflows.personnel_batches
                FOR SELECT TO crm_core_worker USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY local_insert ON workflows.personnel_batches
                FOR INSERT TO crm_core_worker WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY local_update ON workflows.personnel_batches
                FOR UPDATE TO crm_core_worker USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                ) WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );

            CREATE POLICY http_read ON workflows.personnel_batches
                FOR SELECT TO crm_core_runtime USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                );
            CREATE POLICY http_insert ON workflows.personnel_batches
                FOR INSERT TO crm_core_runtime WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND author_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                    AND stopped_at IS NULL
                    AND version = 1
                );
            CREATE POLICY http_stop ON workflows.personnel_batches
                FOR UPDATE TO crm_core_runtime USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND stopped_at IS NULL
                ) WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND stopped_at IS NOT NULL
                );

            -- Row-Level Security and least-privilege grants for workflows.personnel_cases
            ALTER TABLE workflows.personnel_cases ENABLE ROW LEVEL SECURITY;
            ALTER TABLE workflows.personnel_cases FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON workflows.personnel_cases FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT, UPDATE ON workflows.personnel_cases TO crm_core_worker;
            GRANT SELECT ON workflows.personnel_cases TO crm_core_runtime;
            GRANT INSERT (company_id, id, employee_id, draft_ref)
                ON workflows.personnel_cases TO crm_core_runtime;
            GRANT UPDATE (draft_ref, state, version, updated_at)
                ON workflows.personnel_cases TO crm_core_runtime;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON workflows.personnel_cases TO crm_core_maintenance;

            CREATE POLICY local_select ON workflows.personnel_cases
                FOR SELECT TO crm_core_worker USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY local_insert ON workflows.personnel_cases
                FOR INSERT TO crm_core_worker WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY local_update ON workflows.personnel_cases
                FOR UPDATE TO crm_core_worker USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                ) WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );

            CREATE POLICY http_read ON workflows.personnel_cases
                FOR SELECT TO crm_core_runtime USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND (
                        employee_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                        OR batch_id = (SELECT NULLIF(pg_catalog.current_setting('workflows.authorized_personnel_batch_id', true), '')::uuid)
                    )
                );
            CREATE POLICY http_insert ON workflows.personnel_cases
                FOR INSERT TO crm_core_runtime WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND employee_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                    AND state = 'draft'
                    AND version = 1
                );
            CREATE POLICY http_save_draft ON workflows.personnel_cases
                FOR UPDATE TO crm_core_runtime USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND employee_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                    AND state = 'draft'
                ) WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND employee_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                    AND state IN ('draft', 'cancelled')
                );
        SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Expand phase is forward-only under N-1 rollout rules.
    }
};
