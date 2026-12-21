<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'files';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'office_files_owner';
    }

    protected function targetSchema(): string
    {
        return 'files';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS files.signing_evidence (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                envelope_id uuid NOT NULL,
                attempt_id uuid NOT NULL,
                party_id uuid NOT NULL,
                profile_id uuid NOT NULL,
                source_node_id uuid NOT NULL,
                source_revision_kind text NOT NULL CHECK (source_revision_kind IN ('file', 'document')),
                source_revision_id uuid NOT NULL,
                source_digest bytea NOT NULL CHECK (octet_length(source_digest) = 32),
                artifact_node_id uuid NOT NULL,
                artifact_revision_id uuid NOT NULL,
                artifact_digest bytea NOT NULL CHECK (octet_length(artifact_digest) = 32),
                received_at timestamptz NOT NULL,
                verdict text NOT NULL CHECK (verdict IN ('valid', 'invalid')),
                verification_policy text NOT NULL CHECK (length(verification_policy) BETWEEN 1 AND 96),
                receipt_id uuid NOT NULL,
                operation_id uuid NOT NULL,
                input_digest bytea NOT NULL CHECK (octet_length(input_digest) = 32),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, attempt_id, receipt_id),
                UNIQUE (company_id, operation_id)
            );

            CREATE INDEX IF NOT EXISTS signing_evidence_envelope_idx
                ON files.signing_evidence (company_id, envelope_id, received_at DESC, id DESC);

            ALTER TABLE files.signing_evidence ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.signing_evidence FORCE ROW LEVEL SECURITY;

            REVOKE ALL ON files.signing_evidence FROM PUBLIC, office_files_runtime, office_files_worker;

            GRANT SELECT, INSERT ON files.signing_evidence TO office_files_worker;

            GRANT SELECT (
                company_id,
                id,
                envelope_id,
                attempt_id,
                party_id,
                profile_id,
                source_node_id,
                source_revision_kind,
                source_revision_id,
                source_digest,
                artifact_node_id,
                artifact_revision_id,
                artifact_digest,
                received_at,
                verdict,
                receipt_id
            ) ON files.signing_evidence TO office_files_runtime;

            DROP POLICY IF EXISTS signing_evidence_worker_select ON files.signing_evidence;
            CREATE POLICY signing_evidence_worker_select ON files.signing_evidence
                FOR SELECT TO office_files_worker
                USING (
                    company_id = (SELECT NULLIF(current_setting('flexcrm.active_company_id', true), '')::uuid)
                    AND company_id = (SELECT NULLIF(current_setting('vaulter.tenant_id', true), '')::uuid)
                );

            DROP POLICY IF EXISTS signing_evidence_worker_insert ON files.signing_evidence;
            CREATE POLICY signing_evidence_worker_insert ON files.signing_evidence
                FOR INSERT TO office_files_worker
                WITH CHECK (
                    company_id = (SELECT NULLIF(current_setting('flexcrm.active_company_id', true), '')::uuid)
                    AND company_id = (SELECT NULLIF(current_setting('vaulter.tenant_id', true), '')::uuid)
                );

            DROP POLICY IF EXISTS http_evidence_read ON files.signing_evidence;
            CREATE POLICY http_evidence_read ON files.signing_evidence
                FOR SELECT TO office_files_runtime
                USING (
                    company_id = (SELECT NULLIF(current_setting('flexcrm.active_company_id', true), '')::uuid)
                    AND company_id = (SELECT NULLIF(current_setting('vaulter.tenant_id', true), '')::uuid)
                );
        SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Expand migration preserves signing_evidence and its receipts on application rollback (N-1).
    }
};
