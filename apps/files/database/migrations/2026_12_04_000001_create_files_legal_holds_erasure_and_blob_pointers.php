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
            CREATE TABLE IF NOT EXISTS files.blob_pointers (
                id                 uuid         PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id         uuid         NOT NULL,
                company_id         uuid         NOT NULL,
                blob_id            uuid         NOT NULL,
                owner_cell         text         NOT NULL CHECK (owner_cell IN ('crm', 'files', 'messenger', 'feed', 'ai')),
                owner_entity_type  text         COLLATE "C" NOT NULL,
                owner_entity_id    uuid         NOT NULL,
                sha256_plain       char(64)     NOT NULL CHECK (sha256_plain ~ '^[0-9a-f]{64}$'),
                byte_size          bigint       NOT NULL CHECK (byte_size > 0),
                mime_type          varchar(127) NOT NULL,
                scan_status        text         NOT NULL CHECK (scan_status IN ('pending', 'clean', 'infected')),
                dek_wrapped        bytea        NULL,
                dek_shred_lsn      pg_lsn       NULL,
                subject_person_ids uuid[]       NOT NULL DEFAULT '{}',
                s3_disk            text         NULL,
                s3_object_key      text         NULL,
                s3_version_id      text         NULL,
                custody_verified_at timestamptz NULL,
                search_hidden      boolean      NOT NULL DEFAULT false,
                detached_at        timestamptz  NULL,
                created_at         timestamptz  NOT NULL DEFAULT clock_timestamp()
            );

            CREATE INDEX IF NOT EXISTS idx_files_blob_pointers_subjects
                ON files.blob_pointers USING gin (subject_person_ids);
            CREATE INDEX IF NOT EXISTS idx_files_blob_pointers_owner
                ON files.blob_pointers (account_id, owner_cell, owner_entity_id);

            CREATE TABLE IF NOT EXISTS files.legal_holds (
                id                       uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id               uuid        NOT NULL,
                company_id               uuid        NOT NULL,
                scope_type               text        NOT NULL CHECK (scope_type IN ('node', 'folder_subtree', 'entity_drive')),
                scope_id                 uuid        NOT NULL,
                hold_category            text        NOT NULL CHECK (hold_category IN (
                    '402fz_accounting_primary', 'litigation', 'tax_audit', 'regulatory_investigation'
                )),
                legal_basis_code         text        NOT NULL,
                reason                   text        NOT NULL CHECK (char_length(reason) >= 15),
                external_ref             text        NULL,
                status                   text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'released', 'expired')),
                placed_by_user_id        uuid        NOT NULL,
                placed_at                timestamptz NOT NULL DEFAULT clock_timestamp(),
                retain_until             timestamptz NULL,
                released_by_user_id      uuid        NULL,
                dual_control_approver_id uuid        NULL,
                release_reason           text        NULL,
                released_at              timestamptz NULL,
                CONSTRAINT chk_legal_hold_sod CHECK (
                    released_by_user_id IS NULL OR (
                        released_by_user_id <> placed_by_user_id
                        AND dual_control_approver_id IS NOT NULL
                        AND dual_control_approver_id <> released_by_user_id
                        AND char_length(COALESCE(release_reason, '')) >= 20
                    )
                )
            );

            CREATE INDEX IF NOT EXISTS idx_files_legal_holds_active
                ON files.legal_holds (account_id, scope_type, scope_id)
                WHERE status = 'active';

            CREATE OR REPLACE FUNCTION files.trg_legal_holds_forbid_delete()
            RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, files, pg_temp
            AS $$
            BEGIN
                RAISE EXCEPTION 'Physical deletion of legal_holds is prohibited (S12/402-FZ).'
                    USING ERRCODE = '42501';
            END $$;

            REVOKE ALL ON FUNCTION files.trg_legal_holds_forbid_delete() FROM PUBLIC;

            DROP TRIGGER IF EXISTS trg_files_legal_holds_no_delete ON files.legal_holds;
            CREATE TRIGGER trg_files_legal_holds_no_delete
                BEFORE DELETE ON files.legal_holds
                FOR EACH ROW
                EXECUTE FUNCTION files.trg_legal_holds_forbid_delete();

            DROP TRIGGER IF EXISTS trg_files_legal_holds_no_truncate ON files.legal_holds;
            CREATE TRIGGER trg_files_legal_holds_no_truncate
                BEFORE TRUNCATE ON files.legal_holds
                FOR EACH STATEMENT
                EXECUTE FUNCTION files.trg_legal_holds_forbid_delete();

            CREATE TABLE IF NOT EXISTS files.erasure_jobs (
                id                    uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id            uuid        NOT NULL,
                orchestrator_run_id   uuid        NOT NULL UNIQUE,
                subject_person_id     uuid        NULL,
                legal_basis           text        NOT NULL,
                statutory_deadline_at timestamptz NOT NULL,
                state                 text        NOT NULL CHECK (state IN (
                    'nothing_matched', 'awaiting_pitr_horizon', 's3_purging', 'completed',
                    'blocked_by_legal_hold', 'partially_completed_blocked_by_hold', 'failed_retryable'
                )),
                pitr_safe_after       timestamptz NULL,
                rkn179_log_extract    jsonb       COMPRESSION lz4 NULL,
                rkn179_act_node_id    uuid        NULL,
                created_at            timestamptz NOT NULL DEFAULT clock_timestamp(),
                completed_at          timestamptz NULL
            );

            CREATE TABLE IF NOT EXISTS files.erasure_job_items (
                id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id        uuid        NOT NULL,
                erasure_job_id    uuid        NOT NULL REFERENCES files.erasure_jobs(id) ON DELETE CASCADE,
                target_type       text        NOT NULL CHECK (target_type IN ('node', 'blob_pointer')),
                target_id         uuid        NOT NULL,
                state             text        NOT NULL CHECK (state IN ('pending_eval', 'blocked_by_legal_hold', 'dek_shredded', 's3_purged')),
                blocking_hold_ids uuid[]      NOT NULL DEFAULT '{}',
                dek_shred_lsn     pg_lsn      NULL,
                purged_at         timestamptz NULL,
                UNIQUE (erasure_job_id, target_type, target_id)
            );
            SQL);

        // 4-policy InitPlan RLS (flexcrm.*) on files.blob_pointers, files.erasure_jobs, files.erasure_job_items
        $rls->forTable('blob_pointers')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->companyScoped('company_id', 'flexcrm.company_id', 'flexcrm.visible_company_ids', 'flexcrm.company_mode')
            ->applyToTable();
        $db->statement('GRANT SELECT ON TABLE files.blob_pointers TO flexcrm_archiver, flexcrm_replicator');

        $rls->forTable('erasure_jobs')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->applyToTable();
        $db->statement('GRANT SELECT ON TABLE files.erasure_jobs TO flexcrm_archiver, flexcrm_replicator');

        $rls->forTable('erasure_job_items')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->applyToTable();
        $db->statement('GRANT SELECT ON TABLE files.erasure_job_items TO flexcrm_archiver, flexcrm_replicator');

        // files.legal_holds: InitPlan SELECT/INSERT/UPDATE ONLY — strictly NO FOR DELETE RLS policy and NO DELETE grant
        $accountExpr = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id');
        $companyExpr = RlsPolicyBuilder::gucUuidExpr('flexcrm.company_id');
        $visibleExpr = RlsPolicyBuilder::gucUuidArrayExpr('flexcrm.visible_company_ids');
        $modeExpr = RlsPolicyBuilder::gucTextExpr('flexcrm.company_mode');

        $readPredicate = "(\"account_id\" = {$accountExpr} AND (\"company_id\" = {$companyExpr} OR ({$modeExpr} IN ('holding', 'holding_all', 'holding_subtree', 'subtree') AND \"company_id\" = ANY({$visibleExpr}::uuid[]))))";
        $writePredicate = "(\"account_id\" = {$accountExpr} AND \"company_id\" = {$companyExpr})";

        $db->unprepared(<<<SQL
            REVOKE ALL ON TABLE files.legal_holds FROM PUBLIC, office_files_runtime, office_files_worker, office_files_maintenance, office_files_migrator;
            GRANT SELECT, INSERT, UPDATE ON TABLE files.legal_holds TO office_files_runtime, office_files_worker;
            GRANT SELECT, INSERT, UPDATE, MAINTAIN ON TABLE files.legal_holds TO office_files_maintenance;
            GRANT SELECT ON TABLE files.legal_holds TO flexcrm_archiver, flexcrm_replicator;

            ALTER TABLE files.legal_holds ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.legal_holds FORCE ROW LEVEL SECURITY;

            DROP POLICY IF EXISTS p_legal_holds_select ON files.legal_holds;
            CREATE POLICY p_legal_holds_select ON files.legal_holds
                AS PERMISSIVE FOR SELECT TO office_files_runtime, office_files_worker
                USING ({$readPredicate});

            DROP POLICY IF EXISTS p_legal_holds_insert ON files.legal_holds;
            CREATE POLICY p_legal_holds_insert ON files.legal_holds
                AS PERMISSIVE FOR INSERT TO office_files_runtime, office_files_worker
                WITH CHECK ({$writePredicate});

            DROP POLICY IF EXISTS p_legal_holds_update ON files.legal_holds;
            CREATE POLICY p_legal_holds_update ON files.legal_holds
                AS PERMISSIVE FOR UPDATE TO office_files_runtime, office_files_worker
                USING ({$writePredicate})
                WITH CHECK ({$writePredicate});

            DROP POLICY IF EXISTS p_legal_holds_maint_select ON files.legal_holds;
            CREATE POLICY p_legal_holds_maint_select ON files.legal_holds
                AS PERMISSIVE FOR SELECT TO office_files_maintenance
                USING (true);

            DROP POLICY IF EXISTS p_legal_holds_maint_insert ON files.legal_holds;
            CREATE POLICY p_legal_holds_maint_insert ON files.legal_holds
                AS PERMISSIVE FOR INSERT TO office_files_maintenance
                WITH CHECK (true);

            DROP POLICY IF EXISTS p_legal_holds_maint_update ON files.legal_holds;
            CREATE POLICY p_legal_holds_maint_update ON files.legal_holds
                AS PERMISSIVE FOR UPDATE TO office_files_maintenance
                USING (true)
                WITH CHECK (true);
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS files.erasure_job_items;
            DROP TABLE IF EXISTS files.erasure_jobs;
            DROP TRIGGER IF EXISTS trg_files_legal_holds_no_truncate ON files.legal_holds;
            DROP TRIGGER IF EXISTS trg_files_legal_holds_no_delete ON files.legal_holds;
            DROP FUNCTION IF EXISTS files.trg_legal_holds_forbid_delete();
            DROP TABLE IF EXISTS files.legal_holds;
            DROP TABLE IF EXISTS files.blob_pointers;
            SQL);
    }
};
