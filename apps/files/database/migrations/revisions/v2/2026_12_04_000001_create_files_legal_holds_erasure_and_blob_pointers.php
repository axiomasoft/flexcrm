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
                id                         uuid         PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id                 uuid         NOT NULL,
                company_id                 uuid         NOT NULL,
                blob_id                    uuid         NOT NULL,
                node_id                    uuid         NULL,
                owner_cell                 text         NOT NULL CHECK (owner_cell IN ('crm', 'files', 'messenger', 'feed', 'ai')),
                owner_entity_type          text         COLLATE "C" NOT NULL,
                owner_entity_id            uuid         NOT NULL,
                sha256_plain               char(64)     NOT NULL CHECK (sha256_plain ~ '^[0-9a-f]{64}$'),
                byte_size                  bigint       NOT NULL CHECK (byte_size > 0),
                mime_type                  varchar(127) NOT NULL,
                scan_status                text         NOT NULL CHECK (scan_status IN ('pending', 'clean', 'infected')),
                dek_wrapped                bytea        NULL,
                dek_shred_lsn              pg_lsn       NULL,
                subject_person_ids         uuid[]       NOT NULL DEFAULT '{}',
                s3_disk                    text         NULL,
                s3_object_key              text         NULL,
                s3_version_id              text         NULL,
                custody_receipt_version_id text         NULL,
                custody_verified_at        timestamptz  NULL,
                search_hidden              boolean      NOT NULL DEFAULT false,
                detached_at                timestamptz  NULL,
                created_at                 timestamptz  NOT NULL DEFAULT clock_timestamp()
            );

            CREATE INDEX IF NOT EXISTS idx_files_blob_pointers_subjects
                ON files.blob_pointers USING gin (subject_person_ids);
            CREATE INDEX IF NOT EXISTS idx_files_blob_pointers_owner
                ON files.blob_pointers (account_id, owner_cell, owner_entity_id);
            CREATE INDEX IF NOT EXISTS idx_files_blob_pointers_node
                ON files.blob_pointers (account_id, node_id)
                WHERE node_id IS NOT NULL;
            CREATE INDEX IF NOT EXISTS idx_files_blob_pointers_owner_entity
                ON files.blob_pointers (account_id, owner_entity_type, owner_entity_id);

            -- Step 52 originally gave the DocumentVault custody table this name.
            -- Keep its OID, signed release checks, triggers, ACLs and compatibility view.
            DO $custody$
            BEGIN
                IF EXISTS (
                    SELECT FROM pg_catalog.pg_attribute
                     WHERE attrelid = pg_catalog.to_regclass('files.legal_holds') AND NOT attisdropped
                       AND attname = 'break_glass_attestation_sha256'
                ) THEN
                    IF NOT EXISTS (
                        SELECT FROM pg_catalog.pg_rewrite r
                        JOIN pg_catalog.pg_depend d ON d.classid = 'pg_catalog.pg_rewrite'::regclass AND d.objid = r.oid
                        WHERE r.ev_class = pg_catalog.to_regclass('files.doc_legal_holds') AND r.rulename = '_RETURN'
                          AND d.refclassid = 'pg_catalog.pg_class'::regclass
                          AND d.refobjid = 'files.legal_holds'::regclass
                    ) THEN
                        RAISE EXCEPTION 'Cannot identify the DocumentVault custody table';
                    END IF;
                    ALTER TABLE files.legal_holds RENAME TO document_legal_holds;
                END IF;
            END
            $custody$;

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
                    (status <> 'released' AND released_by_user_id IS NULL)
                    OR (
                        status = 'released'
                        AND released_by_user_id IS NOT NULL
                        AND released_by_user_id <> placed_by_user_id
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
                id                     uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id             uuid        NOT NULL,
                orchestrator_run_id    uuid        NOT NULL UNIQUE,
                subject_person_id      uuid        NULL,
                legal_basis            text        NOT NULL,
                statutory_deadline_at  timestamptz NOT NULL,
                state                  text        NOT NULL CHECK (state IN (
                    'nothing_matched', 'awaiting_pitr_horizon', 's3_purging', 'completed',
                    'blocked_by_legal_hold', 'partially_completed_blocked_by_hold', 'failed_retryable'
                )),
                pitr_safe_after        timestamptz NULL,
                jcs_digest             text        NULL,
                idempotency_expires_at timestamptz NULL,
                rkn179_log_extract     jsonb       COMPRESSION lz4 NULL,
                rkn179_act_node_id     uuid        NULL,
                created_at             timestamptz NOT NULL DEFAULT clock_timestamp(),
                completed_at           timestamptz NULL
            );

            CREATE TABLE IF NOT EXISTS files.erasure_job_items (
                id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id        uuid        NOT NULL,
                erasure_job_id    uuid        NOT NULL REFERENCES files.erasure_jobs(id) ON DELETE CASCADE,
                target_type       text        NOT NULL CHECK (target_type IN ('node', 'blob_pointer')),
                target_id         uuid        NOT NULL,
                state             text        NOT NULL CHECK (state IN (
                    'pending_eval', 'blocked_by_legal_hold', 'dek_shredded', 's3_purging', 's3_purged'
                )),
                blocking_hold_ids uuid[]      NOT NULL DEFAULT '{}',
                dek_shred_lsn     pg_lsn      NULL,
                claim_lease_token uuid        NULL,
                claimed_until     timestamptz NULL,
                purged_at         timestamptz NULL,
                UNIQUE (erasure_job_id, target_type, target_id)
            );

            CREATE INDEX IF NOT EXISTS idx_files_erasure_job_items_pitr_claim
                ON files.erasure_job_items (state, dek_shred_lsn, id)
                WHERE state IN ('dek_shredded', 's3_purging');

            CREATE TABLE IF NOT EXISTS files.compliance_idempotency_keys (
                id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id         uuid        NOT NULL,
                operation_id       text        NOT NULL,
                idempotency_key    text        NOT NULL,
                request_jcs_digest text        NOT NULL,
                response_payload   jsonb       NOT NULL,
                expires_at         timestamptz NOT NULL,
                created_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (account_id, operation_id, idempotency_key)
            );

            CREATE TABLE IF NOT EXISTS files.hitl_confirmation_tickets (
                id             uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id     uuid        NOT NULL,
                actor_user_id  uuid        NOT NULL,
                operation_id   text        NOT NULL,
                ticket_hash    char(64)    NOT NULL CHECK (ticket_hash ~ '^[0-9a-f]{64}$'),
                payload_digest text        NOT NULL,
                expires_at     timestamptz NOT NULL,
                consumed_at    timestamptz NULL,
                created_at     timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (account_id, ticket_hash)
            );

            CREATE TABLE IF NOT EXISTS files.rkn179_destruction_acts (
                id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id        uuid        NOT NULL,
                erasure_job_id    uuid        NULL REFERENCES files.erasure_jobs(id) ON DELETE RESTRICT,
                act_node_id       uuid        NOT NULL UNIQUE,
                act_digest_sha256 text        NOT NULL,
                signed_act        jsonb       COMPRESSION lz4 NOT NULL,
                log_extract       jsonb       COMPRESSION lz4 NOT NULL,
                retain_until      timestamptz NOT NULL,
                created_at        timestamptz NOT NULL DEFAULT clock_timestamp()
            );
            SQL);

        // 4-policy InitPlan RLS (flexcrm.*) on files.blob_pointers, files.erasure_jobs, files.erasure_job_items,
        // files.compliance_idempotency_keys, files.hitl_confirmation_tickets, and WORM files.rkn179_destruction_acts
        $rls->forTable('blob_pointers')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->companyScoped('company_id', 'flexcrm.company_id', 'flexcrm.visible_company_ids', 'flexcrm.company_mode')
            ->applyToTable();
        $db->statement('GRANT SELECT ON TABLE files.blob_pointers TO flexcrm_archiver, flexcrm_replicator');
        $db->unprepared(<<<'SQL'
            DROP POLICY IF EXISTS p_blob_pointers_owner_select ON files.blob_pointers;
            CREATE POLICY p_blob_pointers_owner_select ON files.blob_pointers
                AS PERMISSIVE FOR SELECT TO office_files_owner
                USING (true);
            SQL);

        $rls->forTable('erasure_jobs')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->applyToTable();
        $db->statement('GRANT SELECT ON TABLE files.erasure_jobs TO flexcrm_archiver, flexcrm_replicator');
        $db->unprepared(<<<'SQL'
            DROP POLICY IF EXISTS p_erasure_jobs_owner_select ON files.erasure_jobs;
            CREATE POLICY p_erasure_jobs_owner_select ON files.erasure_jobs
                AS PERMISSIVE FOR SELECT TO office_files_owner
                USING (true);
            SQL);

        $rls->forTable('erasure_job_items')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->applyToTable();
        $db->statement('GRANT SELECT ON TABLE files.erasure_job_items TO flexcrm_archiver, flexcrm_replicator');
        $db->unprepared(<<<'SQL'
            DROP POLICY IF EXISTS p_erasure_job_items_owner_select ON files.erasure_job_items;
            CREATE POLICY p_erasure_job_items_owner_select ON files.erasure_job_items
                AS PERMISSIVE FOR SELECT TO office_files_owner
                USING (true);
            SQL);

        $rls->forTable('compliance_idempotency_keys')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->applyToTable();

        $rls->forTable('hitl_confirmation_tickets')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->applyToTable();

        $rls->forTable('rkn179_destruction_acts')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->appendOnlyWorm()
            ->applyToTable();
        $db->statement('GRANT SELECT ON TABLE files.rkn179_destruction_acts TO flexcrm_archiver, flexcrm_replicator');

        $db->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION files.find_subject_blob_targets_v1(
                p_account_id uuid,
                p_subject_person_id uuid
            ) RETURNS TABLE (
                target_id uuid,
                company_id uuid,
                owner_entity_id uuid,
                owner_entity_type text,
                node_id uuid
            )
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, files, pg_temp
            AS $$
            BEGIN
                IF p_account_id IS NULL
                    OR p_account_id IS DISTINCT FROM NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                THEN
                    RAISE EXCEPTION 'Tenant account binding required for subject enumeration.'
                        USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                SELECT
                    bp.id AS target_id,
                    bp.company_id,
                    bp.owner_entity_id,
                    bp.owner_entity_type,
                    COALESCE(bp.node_id, CASE WHEN bp.owner_entity_type = 'files.node' THEN bp.owner_entity_id ELSE NULL END) AS node_id
                FROM files.blob_pointers bp
                WHERE bp.account_id = p_account_id
                  AND bp.subject_person_ids @> ARRAY[p_subject_person_id]
                  AND bp.dek_shred_lsn IS NULL
                ORDER BY bp.created_at ASC, bp.id ASC;
            END $$;

            REVOKE ALL ON FUNCTION files.find_subject_blob_targets_v1(uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION files.find_subject_blob_targets_v1(uuid, uuid)
                TO office_files_runtime, office_files_worker, office_files_maintenance;

            CREATE OR REPLACE FUNCTION files.list_pitr_pending_tenants_v1(
                p_account_id uuid DEFAULT NULL
            ) RETURNS TABLE (
                account_id uuid,
                company_id uuid
            )
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, files, pg_temp
            AS $$
            BEGIN
                IF current_user NOT IN ('office_files_worker', 'office_files_maintenance', 'office_files_owner', 'office_files_migrator') THEN
                    RAISE EXCEPTION 'Unauthorized role "%" for cross-tenant PITR tenant discovery.', current_user
                        USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                SELECT DISTINCT
                    i.account_id,
                    bp.company_id
                FROM files.erasure_job_items i
                JOIN files.erasure_jobs j
                  ON j.id = i.erasure_job_id
                 AND j.account_id = i.account_id
                JOIN files.blob_pointers bp
                  ON bp.account_id = i.account_id
                 AND (
                     (i.target_type = 'blob_pointer' AND bp.id = i.target_id)
                     OR (
                         i.target_type = 'node'
                         AND (
                             bp.node_id = i.target_id
                             OR (bp.owner_entity_type = 'files.node' AND bp.owner_entity_id = i.target_id)
                         )
                     )
                 )
                WHERE (p_account_id IS NULL OR i.account_id = p_account_id)
                  AND (
                      i.state = 'dek_shredded'
                      OR (i.state = 's3_purging' AND i.claimed_until IS NOT NULL AND i.claimed_until < pg_catalog.now())
                  )
                ORDER BY i.account_id ASC, bp.company_id ASC;
            END $$;

            REVOKE ALL ON FUNCTION files.list_pitr_pending_tenants_v1(uuid) FROM PUBLIC, office_files_runtime;
            GRANT EXECUTE ON FUNCTION files.list_pitr_pending_tenants_v1(uuid)
                TO office_files_worker, office_files_maintenance;
            SQL);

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

            CREATE OR REPLACE FUNCTION files.resolve_node_companies_v1(
                p_account_id uuid,
                p_node_ids uuid[]
            ) RETURNS TABLE (
                node_id uuid,
                company_id uuid
            )
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, files, pg_temp
            AS $$
            BEGIN
                IF p_account_id IS NULL
                    OR p_account_id IS DISTINCT FROM NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                THEN
                    RAISE EXCEPTION 'Tenant account binding required for node company resolution.'
                        USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                SELECT DISTINCT
                    COALESCE(bp.node_id, bp.owner_entity_id) AS node_id,
                    bp.company_id
                FROM files.blob_pointers bp
                WHERE bp.account_id = p_account_id
                  AND (
                      bp.node_id = ANY(p_node_ids)
                      OR (bp.owner_entity_type = 'files.node' AND bp.owner_entity_id = ANY(p_node_ids))
                  );
            END $$;

            REVOKE ALL ON FUNCTION files.resolve_node_companies_v1(uuid, uuid[]) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION files.resolve_node_companies_v1(uuid, uuid[])
                TO office_files_runtime, office_files_worker, office_files_maintenance;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS files.resolve_node_companies_v1(uuid, uuid[]);
            DROP FUNCTION IF EXISTS files.list_pitr_pending_tenants_v1(uuid);
            DROP FUNCTION IF EXISTS files.find_subject_blob_targets_v1(uuid, uuid);
            DROP TABLE IF EXISTS files.rkn179_destruction_acts;
            DROP TABLE IF EXISTS files.hitl_confirmation_tickets;
            DROP TABLE IF EXISTS files.compliance_idempotency_keys;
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
