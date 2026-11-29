<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reference Laravel 13.44+ Migration (Tenant DB `acc_<hex>` — Schema `files`).
 *
 * Scope (`apps/office-files`):
 *  - Materialized Closure Table `files.v_node_ancestors` (`crosses_boundary`) implementing
 *    Limited Access (`inherit_grants = false`) without explicit DENY (`PR-V1` rejected).
 *  - Local zero-import morphMap projections (`files.ref_org_members`, `ref_org_users`,
 *    `ref_acc_roles`, `ref_org_companies`, `ref_org_departments` `ext.ltree`) &
 *    `files.crm_entity_acl_entries` (`SELECT`-only for `office_files_runtime`; written strictly
 *    by `office_files_worker` projection consumers — `L2-21`).
 *  - Dual-track Zero-AGPL Document Templates (`files.doc_templates`, `doc_template_versions`,
 *    `doc_render_jobs` with RFC 8785 JCS idempotency).
 *  - 402-FZ Statutory Legal Holds (`files.doc_legal_holds` + append-only WORM audit table
 *    `files.doc_legal_hold_events`, ZERO `ON DELETE RESTRICT` FKs to `v_*`, paired with upstream
 *    `Vaulter\Drive\Contracts\NodeDeletionGuard` SPI -> HTTP 423 Locked) with PL/pgSQL WORM trigger,
 *    direct `UPDATE` revoked from `office_files_runtime` & `office_files_worker`, and 3 separately
 *    granted `SECURITY DEFINER` operations (`files.extend_legal_hold_v1`,
 *    `files.release_expired_legal_hold_v1`, and 2-person `office_files_maintenance`-only
 *    `files.break_glass_release_legal_hold_v1`) installed in privileged DBA bootstrap (`L2-02`, `L2-22`).
 *  - Dual-GUC Parity Note (`L2-23`):
 *    Every `TenantSqlTransaction::run()` in `apps/office-files` MUST set BOTH `flexcrm.company_id`
 *    AND `vaulter.tenant_id` in the same 1-RTT CTE (`vaulter.tenant_id = flexcrm.company_id`).
 *    Inside `PurgeDriveStepAction`'s `Tenancy::without()` block, `FlexCrmLegalHoldDeletionGuard`
 *    obtains the trusted tenant UUID from `$drive->tenant_id` (or the job's trusted operation tenant
 *    ref), fails closed if absent, and executes ONE parameterized `SELECT pg_catalog.set_config(...)`
 *    setting all 3 GUCs BEFORE looking up `$drive` / reading `files.doc_legal_holds`:
 *      `SELECT pg_catalog.set_config('flexcrm.company_id', $1, true),`
 *      `       pg_catalog.set_config('flexcrm.visible_company_ids', ARRAY[$1::uuid]::text, true),`
 *      `       pg_catalog.set_config('vaulter.tenant_id', $1, true);`
 *  - Post-vendor `files.v_ai_dispatches` hardening (`L2-25`, `R2-44`): fails closed if required vendor
 *    tables are absent, backfills & validates ALL rows (incl. pre-populated non-null rows!) against
 *    `files.v_ai_owner_routes(proposal_id)`, installs `trg_v_ai_dispatches_sync_company`, sets
 *    `NOT NULL`, applies 4-policy `ENABLE + FORCE RLS`, and tears down cleanly in `down()`.
 *  - Command-specific 4-policy Template A with outer `::uuid[]` cast (`L2-01`, `L2-06`).
 *
 * @see plan/specs/ddl/04-office-files.md
 * @see plan/decisions/04-dms-vaulter-office.md (ADR-027..ADR-034)
 */
return new class extends Migration
{
    /** @var string|null */
    protected $connection = 'tenant_direct';

    public function up(): void
    {
        $conn = $this->getConnection() ?? (string) config('database.default');
        $db = DB::connection($conn);
        $bootstrapDb = config()->has('database.connections.tenant_bootstrap_admin')
            ? DB::connection('tenant_bootstrap_admin')
            : $db;
        $schema = Schema::connection($conn);

        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';

            CREATE SCHEMA IF NOT EXISTS files AUTHORIZATION office_files_owner;
            REVOKE ALL ON SCHEMA files FROM PUBLIC;
            GRANT USAGE ON SCHEMA files
                TO office_files_runtime, office_files_worker, office_files_maintenance, office_files_migrator,
                   org_tree_reader, flexcrm_archiver, flexcrm_replicator;
        SQL);

        // =====================================================================
        // 1. Hierarchical DMS Closure Table (`files.v_node_ancestors`)
        //    Limited Access (`inherit_grants = false`) via `crosses_boundary`
        // =====================================================================
        $schema->create('files.v_node_ancestors', static function (Blueprint $table): void {
            $table->uuid('tenant_id'); // Mirrors Vaulter `tenant_id` === `flexcrm.company_id`
            $table->uuid('drive_id');
            $table->uuid('ancestor_id');
            $table->uuid('descendant_id');
            $table->smallInteger('depth');
            $table->boolean('crosses_boundary')->default(false);

            $table->primary(['tenant_id', 'drive_id', 'ancestor_id', 'descendant_id'], 'pk_v_node_ancestors');
            $table->index(['tenant_id', 'drive_id', 'descendant_id', 'depth'], 'idx_v_node_ancestors_desc_full');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE files.v_node_ancestors
                ADD CONSTRAINT chk_v_node_ancestors_depth
                    CHECK (depth >= 0 AND (depth = 0) = (ancestor_id = descendant_id)),
                ADD CONSTRAINT chk_v_node_ancestors_self_open
                    CHECK (depth > 0 OR crosses_boundary = false);

            -- Partial covering indexes for zero-boundary subtree visibility resolution
            CREATE INDEX idx_v_node_ancestors_open_anc
                ON files.v_node_ancestors (tenant_id, drive_id, ancestor_id, descendant_id)
                INCLUDE (depth)
                WHERE crosses_boundary = false;

            CREATE INDEX idx_v_node_ancestors_open_desc
                ON files.v_node_ancestors (tenant_id, drive_id, descendant_id, ancestor_id)
                INCLUDE (depth)
                WHERE crosses_boundary = false;

            -- Attach intra-schema cascade FKs when upstream files.v_nodes is present
            DO $$
            BEGIN
                IF to_regclass('files.v_nodes') IS NOT NULL THEN
                    ALTER TABLE files.v_node_ancestors
                        ADD CONSTRAINT fk_v_node_ancestors_anc
                            FOREIGN KEY (ancestor_id) REFERENCES files.v_nodes (id) ON DELETE CASCADE,
                        ADD CONSTRAINT fk_v_node_ancestors_desc
                            FOREIGN KEY (descendant_id) REFERENCES files.v_nodes (id) ON DELETE CASCADE;
                END IF;
            END;
            $$;
        SQL);

        // =====================================================================
        // 2. Local Morph-Mapped Projections (`ref_org_*` & `crm_entity_acl_entries`)
        //    Zero cross-cell PHP imports from `apps/crm-core` (Deptrac-enforced)
        // =====================================================================
        $schema->create('files.ref_org_users', static function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->uuid('id');
            $table->boolean('is_active')->default(true);
            $table->timestampTz('synced_at')->useCurrent();

            $table->primary(['company_id', 'id'], 'pk_ref_org_users');
        });

        $schema->create('files.ref_acc_roles', static function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->uuid('id');
            $table->text('slug');
            $table->timestampTz('synced_at')->useCurrent();

            $table->primary(['company_id', 'id'], 'pk_ref_acc_roles');
        });

        $schema->create('files.ref_org_companies', static function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->uuid('id');
            $table->timestampTz('synced_at')->useCurrent();

            $table->primary(['company_id', 'id'], 'pk_ref_org_companies');
        });

        $schema->create('files.ref_org_departments', static function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->uuid('id');
            $table->timestampTz('synced_at')->useCurrent();

            $table->primary(['company_id', 'id'], 'pk_ref_org_departments');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE files.ref_org_departments
                ADD COLUMN path ext.ltree NOT NULL;

            CREATE INDEX idx_ref_org_departments_path_gist
                ON files.ref_org_departments USING gist (company_id ext.gist_uuid_ops, path ext.gist_ltree_ops(siglen=64));
        SQL);

        // 2.5 files.ref_org_members (0-RTT subjectsFor($actor) dept & head resolution)
        $schema->create('files.ref_org_members', static function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->uuid('user_id');
            $table->uuid('department_id');
            $table->text('member_role')->default('member');
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestampTz('synced_at')->useCurrent();

            $table->primary(['company_id', 'user_id', 'department_id'], 'pk_ref_org_members');
            $table->index(['company_id', 'department_id', 'is_active'], 'idx_ref_org_members_dept');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE files.ref_org_members
                ADD CONSTRAINT chk_ref_org_members_role
                    CHECK (member_role IN ('member', 'head', 'deputy'));
        SQL);

        // 2.6 files.crm_entity_acl_entries (synced from crm-core Outbox + pre-TX WireClient prefetch)
        $schema->create('files.crm_entity_acl_entries', static function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->uuid('drive_id');
            $table->text('subject_type');
            $table->uuid('subject_id');
            $table->text('entity_type');
            $table->uuid('entity_id');
            $table->bigInteger('acl_epoch')->default(1);
            $table->text('vaulter_role');
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['company_id', 'drive_id', 'subject_type', 'subject_id'], 'pk_crm_entity_acl_entries');
            $table->index(['company_id', 'entity_type', 'entity_id'], 'idx_crm_entity_acl_entity');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE files.crm_entity_acl_entries
                ADD CONSTRAINT chk_crm_entity_acl_subject_type
                    CHECK (subject_type IN ('org_user', 'acc_role', 'org_company', 'org_department')),
                ADD CONSTRAINT chk_crm_entity_acl_entity_type
                    CHECK (entity_type IN ('crm_deal', 'cns_object')),
                ADD CONSTRAINT chk_crm_entity_acl_vaulter_role
                    CHECK (vaulter_role IN ('previewer', 'reader', 'commenter', 'writer', 'organizer', 'owner')),
                ADD CONSTRAINT chk_crm_entity_acl_epoch
                    CHECK (acl_epoch >= 1);
        SQL);

        // =====================================================================
        // 3. Dual-Track Zero-AGPL Document Templates & Render Jobs
        // =====================================================================
        $schema->create('files.doc_templates', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->text('code');
            $table->text('title');
            $table->text('engine');
            $table->text('entity_scope');
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->uuid('active_version_id')->nullable();
            $table->uuid('created_by_user_id');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'code'], 'uq_doc_templates_code');
            $table->index(['company_id', 'entity_scope', 'is_active'], 'idx_doc_templates_scope');
        });

        $schema->create('files.doc_template_versions', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('template_id');
            $table->integer('version_no');
            $table->uuid('source_node_id'); // Logical Vaulter ref (zero ON DELETE RESTRICT FK to v_*)
            $table->uuid('source_revision_id');
            $table->char('source_blob_sha256', 64);
            $table->jsonb('schema_variables')->default(DB::raw("'[]'::jsonb"));
            $table->jsonb('sanitizer_report')->default(DB::raw("'{}'::jsonb"));
            $table->uuid('created_by_user_id');
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('template_id', 'fk_doc_tpl_versions_tpl')
                ->references('id')->on('files.doc_templates')->cascadeOnDelete();

            $table->unique(['company_id', 'template_id', 'version_no'], 'uq_doc_tpl_versions_no');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE files.doc_templates
                ADD CONSTRAINT chk_doc_templates_engine
                    CHECK (engine IN ('typst_system', 'ooxml_declarative', 'tiptap_typst')),
                ADD CONSTRAINT fk_doc_templates_active_version
                    FOREIGN KEY (active_version_id)
                    REFERENCES files.doc_template_versions (id)
                    ON DELETE SET NULL
                    DEFERRABLE INITIALLY DEFERRED;

            ALTER TABLE files.doc_template_versions
                ADD CONSTRAINT chk_doc_tpl_versions_no CHECK (version_no > 0);
        SQL);

        $schema->create('files.doc_render_jobs', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->string('idempotency_key', 96); // RFC 8785 JCS `jcs-sha256-v1:...`
            $table->uuid('template_id');
            $table->uuid('template_version_id');
            $table->uuid('target_drive_id');
            $table->uuid('target_folder_node_id');
            $table->text('output_format');
            $table->text('status')->default('queued');
            $table->text('source_entity_type')->nullable();
            $table->uuid('source_entity_id')->nullable();
            $table->jsonb('data_snapshot_jcs');
            $table->char('data_snapshot_sha256', 64);
            $table->uuid('output_node_id')->nullable();
            $table->uuid('output_revision_id')->nullable();
            $table->text('output_blob_ref')->nullable();
            $table->char('output_sha256', 64)->nullable();
            $table->bigInteger('output_size_bytes')->nullable();
            $table->uuid('requested_by_user_id');
            $table->uuid('requested_active_role');
            $table->text('error_code')->nullable();
            $table->text('error_detail')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('template_id', 'fk_doc_render_jobs_tpl')
                ->references('id')->on('files.doc_templates')->restrictOnDelete();
            $table->foreign('template_version_id', 'fk_doc_render_jobs_tpl_ver')
                ->references('id')->on('files.doc_template_versions')->restrictOnDelete();

            $table->unique(['company_id', 'idempotency_key'], 'uq_doc_render_jobs_idempotency');
            $table->index(['company_id', 'status', 'created_at'], 'idx_doc_render_jobs_status');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE files.doc_render_jobs
                ADD CONSTRAINT chk_doc_render_jobs_format
                    CHECK (output_format IN ('docx', 'pdf', 'pdf_a2b')),
                ADD CONSTRAINT chk_doc_render_jobs_status
                    CHECK (status IN ('queued', 'rendering', 'completed', 'failed')),
                ADD CONSTRAINT chk_doc_render_jobs_completed_artifacts
                    CHECK (
                        status <> 'completed'
                        OR (
                            output_node_id IS NOT NULL
                            AND output_revision_id IS NOT NULL
                            AND output_blob_ref IS NOT NULL
                            AND output_sha256 IS NOT NULL
                        )
                    );
        SQL);

        // =====================================================================
        // 4. 402-FZ Statutory Legal Holds (`files.doc_legal_holds`) + WORM Trigger
        //    ZERO `ON DELETE RESTRICT` FKs to `v_*`; guarded via `NodeDeletionGuard` SPI
        // =====================================================================
        $schema->create('files.doc_legal_holds', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('drive_id');
            $table->text('target_type');
            $table->uuid('target_id');
            $table->text('basis_code');
            $table->text('case_reference')->nullable();
            $table->smallInteger('reporting_year')->nullable();
            $table->smallInteger('retention_years')->nullable();
            $table->timestampTz('hold_until')->nullable();
            $table->uuid('placed_by_user_id');
            $table->timestampTz('placed_at')->useCurrent();
            $table->timestampTz('released_at')->nullable();
            $table->uuid('released_by_user_id')->nullable();
            $table->text('release_reason')->nullable();
        });

        // 4.1 Append-only WORM audit trail for legal hold extensions & releases (L2-22)
        $schema->create('files.doc_legal_hold_events', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('hold_id');
            $table->text('event_kind');
            $table->uuid('primary_actor_id');
            $table->uuid('secondary_actor_id')->nullable();
            $table->text('ticket_ref')->nullable();
            $table->text('attestation_digest')->nullable();
            $table->timestampTz('previous_hold_until')->nullable();
            $table->timestampTz('new_hold_until')->nullable();
            $table->text('reason');
            $table->timestampTz('occurred_at')->useCurrent();

            $table->foreign('hold_id', 'fk_doc_legal_hold_events_hold')
                ->references('id')->on('files.doc_legal_holds')->restrictOnDelete();

            $table->index(['company_id', 'hold_id', 'occurred_at'], 'idx_doc_legal_hold_events_hold');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE files.doc_legal_hold_events
                ADD CONSTRAINT chk_doc_legal_hold_events_kind
                    CHECK (event_kind IN ('extended', 'released_expired', 'break_glass_released')),
                ADD CONSTRAINT chk_doc_legal_hold_events_dual_control
                    CHECK (
                        event_kind <> 'break_glass_released'
                        OR (
                            secondary_actor_id IS NOT NULL
                            AND primary_actor_id <> secondary_actor_id
                            AND ticket_ref IS NOT NULL
                            AND char_length(btrim(ticket_ref)) >= 6
                            AND attestation_digest IS NOT NULL
                            AND attestation_digest ~ '^[0-9a-f]{64}$'
                        )
                    );

            CREATE OR REPLACE FUNCTION files.trg_doc_legal_hold_events_worm()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                RAISE EXCEPTION 'files.doc_legal_hold_events is strictly append-only (WORM, 402-FZ)'
                    USING ERRCODE = '42501';
            END;
            $$;

            CREATE TRIGGER trg_doc_legal_hold_events_no_ud
                BEFORE UPDATE OR DELETE ON files.doc_legal_hold_events
                FOR EACH ROW
                EXECUTE FUNCTION files.trg_doc_legal_hold_events_worm();

            CREATE TRIGGER trg_doc_legal_hold_events_no_trunc
                BEFORE TRUNCATE ON files.doc_legal_hold_events
                FOR EACH STATEMENT
                EXECUTE FUNCTION files.trg_doc_legal_hold_events_worm();

            ALTER TABLE files.doc_legal_holds
                ADD CONSTRAINT chk_doc_legal_holds_target_type
                    CHECK (target_type IN ('drive', 'node', 'file_revision')),
                ADD CONSTRAINT chk_doc_legal_holds_basis
                    CHECK (basis_code IN ('fz402_art29', 'nk_art23', 'hr_archive', 'litigation', 'audit')),
                ADD CONSTRAINT chk_doc_legal_holds_reporting_year
                    CHECK (reporting_year IS NULL OR reporting_year BETWEEN 1990 AND 2200),
                ADD CONSTRAINT chk_doc_legal_holds_retention_years
                    CHECK (retention_years IS NULL OR retention_years >= 5),
                ADD CONSTRAINT chk_doc_legal_holds_statutory_fields
                    CHECK (
                        basis_code NOT IN ('fz402_art29', 'nk_art23', 'hr_archive')
                        OR (reporting_year IS NOT NULL AND retention_years IS NOT NULL AND hold_until IS NOT NULL)
                    ),
                ADD CONSTRAINT chk_doc_legal_holds_release_fields
                    CHECK (
                        (released_at IS NULL AND released_by_user_id IS NULL AND release_reason IS NULL)
                        OR (
                            released_at IS NOT NULL
                            AND released_by_user_id IS NOT NULL
                            AND release_reason IS NOT NULL
                            AND char_length(btrim(release_reason)) >= 10
                        )
                    );

            CREATE INDEX idx_doc_legal_holds_active_target
                ON files.doc_legal_holds (company_id, target_type, target_id, id)
                WHERE released_at IS NULL;

            CREATE INDEX idx_doc_legal_holds_active_drive
                ON files.doc_legal_holds (company_id, drive_id, id)
                WHERE released_at IS NULL;

            -- 402-FZ WORM & Statutory Retention Floor Trigger (L2-22):
            -- Freezes company_id, drive_id, target_type, target_id (node_id/revision_id), basis_code,
            -- reporting_year, placed_by_user_id, placed_at after placement; enforces non-shortening
            -- hold_until >= (reporting_year + GREATEST(5, retention_years) + 1)-01-01T00:00:00Z;
            -- binds early statutory release strictly to privileged office_files_maintenance break-glass
            -- (ZERO unprivileged runtime GUC flags!).
            CREATE OR REPLACE FUNCTION files.trg_doc_legal_holds_enforce()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_min_years      integer;
                v_expected_until timestamptz;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Physical DELETE on files.doc_legal_holds prohibited (402-FZ Art. 29)'
                        USING ERRCODE = '42501';
                END IF;

                IF NEW.basis_code IN ('fz402_art29', 'nk_art23', 'hr_archive') THEN
                    v_min_years := GREATEST(5, NEW.retention_years);
                    v_expected_until := pg_catalog.make_timestamptz(
                        NEW.reporting_year + v_min_years + 1, 1, 1, 0, 0, 0, 'UTC'
                    );
                    IF NEW.hold_until < v_expected_until THEN
                        RAISE EXCEPTION 'hold_until (%) is earlier than statutory minimum (%)',
                            NEW.hold_until, v_expected_until
                            USING ERRCODE = '22023';
                    END IF;
                END IF;

                IF TG_OP = 'UPDATE' THEN
                    IF OLD.released_at IS NOT NULL THEN
                        RAISE EXCEPTION 'Released legal hold row is permanently immutable'
                            USING ERRCODE = '42501';
                    END IF;

                    -- L2-22: Freeze protected target identity, company, drive, and statutory basis
                    IF NEW.company_id IS DISTINCT FROM OLD.company_id
                       OR NEW.drive_id IS DISTINCT FROM OLD.drive_id
                       OR NEW.target_type IS DISTINCT FROM OLD.target_type
                       OR NEW.target_id IS DISTINCT FROM OLD.target_id
                       OR NEW.basis_code IS DISTINCT FROM OLD.basis_code
                       OR NEW.reporting_year IS DISTINCT FROM OLD.reporting_year
                       OR NEW.placed_by_user_id IS DISTINCT FROM OLD.placed_by_user_id
                       OR NEW.placed_at IS DISTINCT FROM OLD.placed_at
                    THEN
                        RAISE EXCEPTION 'Legal hold company_id, drive_id, target, and statutory basis are immutable after placement'
                            USING ERRCODE = '42501';
                    END IF;

                    IF OLD.retention_years IS NOT NULL
                       AND (NEW.retention_years IS NULL OR NEW.retention_years < OLD.retention_years)
                    THEN
                        RAISE EXCEPTION 'Cannot decrease retention_years on an active legal hold'
                            USING ERRCODE = '42501';
                    END IF;

                    IF (OLD.hold_until IS NULL AND NEW.hold_until IS NOT NULL)
                       OR (OLD.hold_until IS NOT NULL AND (NEW.hold_until IS NULL OR NEW.hold_until < OLD.hold_until))
                    THEN
                        RAISE EXCEPTION 'Cannot clear or shorten hold_until on an active legal hold'
                            USING ERRCODE = '42501';
                    END IF;

                    IF NEW.released_at IS NOT NULL
                       AND OLD.basis_code IN ('fz402_art29', 'nk_art23', 'hr_archive')
                       AND (OLD.hold_until IS NULL OR OLD.hold_until >= now())
                       AND (
                           current_user NOT IN ('org_tree_reader', 'office_files_owner', 'office_files_maintenance')
                           OR NOT pg_catalog.pg_has_role(session_user, 'office_files_maintenance', 'MEMBER')
                       )
                    THEN
                        RAISE EXCEPTION 'Cannot release unexpired statutory 402-FZ hold prior to % without 2-person office_files_maintenance break-glass',
                            OLD.hold_until
                            USING ERRCODE = '42501';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER trg_doc_legal_holds_guard
                BEFORE INSERT OR UPDATE OR DELETE ON files.doc_legal_holds
                FOR EACH ROW
                EXECUTE FUNCTION files.trg_doc_legal_holds_enforce();

            -- Narrow definer write exceptions for org_tree_reader (L2-22 / L2-37)
            GRANT SELECT, UPDATE (case_reference, retention_years, hold_until, released_at, released_by_user_id, release_reason)
                ON files.doc_legal_holds TO org_tree_reader;
            GRANT INSERT ON files.doc_legal_hold_events TO org_tree_reader;
        SQL);

        $bootstrapDb->unprepared(<<<'SQL'
            -- Privileged DBA bootstrap step (flexcrm_bootstrap_admin): install 3 separately granted
            -- org_tree_reader-owned SECURITY DEFINER legal hold operations (L2-02, L2-22).
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';

            DO $$
            BEGIN
                IF NOT pg_catalog.pg_has_role(current_user, 'org_tree_reader', 'MEMBER') THEN
                    RAISE EXCEPTION 'L2-02: privileged DBA bootstrap role (flexcrm_bootstrap_admin) with org_tree_reader membership required'
                        USING ERRCODE = '42501';
                END IF;
            END;
            $$;

            GRANT CREATE ON SCHEMA files TO org_tree_reader;
            SET LOCAL ROLE org_tree_reader;

            -- 4.1a L2-22 Op 1: Audited monotonic legal-hold extension (runtime & worker)
            CREATE OR REPLACE FUNCTION files.extend_legal_hold_v1(
                p_hold_id uuid,
                p_new_hold_until timestamptz,
                p_new_retention_years smallint DEFAULT NULL,
                p_reason text DEFAULT NULL
            ) RETURNS boolean
            LANGUAGE plpgsql
            VOLATILE
            SECURITY DEFINER
            SET search_path = pg_catalog, files, pg_temp
            AS $$
            DECLARE
                v_ctx_account uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
                v_ctx_company uuid := NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid;
                v_ctx_actor   uuid := NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid;
                v_vis_cids    uuid[] := COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]);
                v_hold        files.doc_legal_holds%ROWTYPE;
            BEGIN
                IF v_ctx_account IS NULL
                   OR v_ctx_company IS NULL
                   OR v_ctx_actor IS NULL
                   OR NOT (v_ctx_company = ANY(v_vis_cids))
                THEN
                    RAISE EXCEPTION 'legal_hold_extend_context_denied' USING ERRCODE = '42501';
                END IF;

                IF p_new_hold_until IS NULL THEN
                    RAISE EXCEPTION 'legal_hold_extend_until_required' USING ERRCODE = '22023';
                END IF;

                SELECT * INTO v_hold
                  FROM files.doc_legal_holds
                 WHERE id = p_hold_id
                   AND company_id = v_ctx_company
                   FOR UPDATE;

                IF NOT FOUND THEN
                    RETURN false;
                END IF;

                IF v_hold.released_at IS NOT NULL THEN
                    RAISE EXCEPTION 'Released legal hold row is permanently immutable' USING ERRCODE = '42501';
                END IF;

                IF v_hold.hold_until IS NULL OR p_new_hold_until <= v_hold.hold_until THEN
                    RAISE EXCEPTION 'legal_hold_extend_must_increase: new hold_until (%) must exceed current (%)',
                        p_new_hold_until, v_hold.hold_until
                        USING ERRCODE = '22023';
                END IF;

                IF p_new_retention_years IS NOT NULL
                   AND v_hold.retention_years IS NOT NULL
                   AND p_new_retention_years < v_hold.retention_years
                THEN
                    RAISE EXCEPTION 'Cannot decrease retention_years on an active legal hold' USING ERRCODE = '42501';
                END IF;

                UPDATE files.doc_legal_holds
                   SET hold_until      = p_new_hold_until,
                       retention_years = COALESCE(p_new_retention_years, retention_years)
                 WHERE id = v_hold.id
                   AND company_id = v_ctx_company;

                INSERT INTO files.doc_legal_hold_events (
                    company_id, hold_id, event_kind, primary_actor_id,
                    previous_hold_until, new_hold_until, reason, occurred_at
                ) VALUES (
                    v_ctx_company, v_hold.id, 'extended', v_ctx_actor,
                    v_hold.hold_until, p_new_hold_until,
                    COALESCE(NULLIF(btrim(COALESCE(p_reason, '')), ''), 'Monotonic retention extension'),
                    now()
                );

                RETURN true;
            END;
            $$;

            -- 4.1b L2-22 Op 2: Audited release of EXPIRED legal hold (strictly now() > hold_until!)
            CREATE OR REPLACE FUNCTION files.release_expired_legal_hold_v1(
                p_hold_id uuid,
                p_reason text
            ) RETURNS boolean
            LANGUAGE plpgsql
            VOLATILE
            SECURITY DEFINER
            SET search_path = pg_catalog, files, pg_temp
            AS $$
            DECLARE
                v_ctx_account uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
                v_ctx_company uuid := NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid;
                v_ctx_actor   uuid := NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid;
                v_vis_cids    uuid[] := COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]);
                v_hold        files.doc_legal_holds%ROWTYPE;
            BEGIN
                IF v_ctx_account IS NULL
                   OR v_ctx_company IS NULL
                   OR v_ctx_actor IS NULL
                   OR NOT (v_ctx_company = ANY(v_vis_cids))
                THEN
                    RAISE EXCEPTION 'legal_hold_release_context_denied' USING ERRCODE = '42501';
                END IF;

                IF p_reason IS NULL OR char_length(btrim(p_reason)) < 10 THEN
                    RAISE EXCEPTION 'legal_hold_release_reason_too_short' USING ERRCODE = '22023';
                END IF;

                SELECT * INTO v_hold
                  FROM files.doc_legal_holds
                 WHERE id = p_hold_id
                   AND company_id = v_ctx_company
                   FOR UPDATE;

                IF NOT FOUND THEN
                    RETURN false;
                END IF;

                IF v_hold.released_at IS NOT NULL THEN
                    RAISE EXCEPTION 'Released legal hold row is permanently immutable' USING ERRCODE = '42501';
                END IF;

                -- L2-22: Strictly require now() > hold_until (unexpired or indefinite holds require break-glass!)
                IF v_hold.hold_until IS NULL OR NOT (now() > v_hold.hold_until) THEN
                    RAISE EXCEPTION 'legal_hold_not_expired: hold % cannot be released until after %',
                        v_hold.id, v_hold.hold_until
                        USING ERRCODE = '42501';
                END IF;

                UPDATE files.doc_legal_holds
                   SET released_at         = now(),
                       released_by_user_id = v_ctx_actor,
                       release_reason      = btrim(p_reason)
                 WHERE id = v_hold.id
                   AND company_id = v_ctx_company;

                INSERT INTO files.doc_legal_hold_events (
                    company_id, hold_id, event_kind, primary_actor_id,
                    previous_hold_until, new_hold_until, reason, occurred_at
                ) VALUES (
                    v_ctx_company, v_hold.id, 'released_expired', v_ctx_actor,
                    v_hold.hold_until, v_hold.hold_until, btrim(p_reason), now()
                );

                RETURN true;
            END;
            $$;

            -- 4.1c L2-22 Op 3: 2-person dual-control break-glass release (STRICTLY office_files_maintenance ONLY!)
            CREATE OR REPLACE FUNCTION files.break_glass_release_legal_hold_v1(
                p_hold_id uuid,
                p_actor_1 uuid,
                p_actor_2 uuid,
                p_ticket_ref text,
                p_attestation_digest text
            ) RETURNS boolean
            LANGUAGE plpgsql
            VOLATILE
            SECURITY DEFINER
            SET search_path = pg_catalog, files, pg_temp
            AS $$
            DECLARE
                v_ctx_company uuid := NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid;
                v_is_system   boolean := (pg_catalog.current_setting('flexcrm.company_mode', true) = 'system');
                v_hold        files.doc_legal_holds%ROWTYPE;
                v_reason      text;
            BEGIN
                IF NOT pg_catalog.pg_has_role(session_user, 'office_files_maintenance', 'MEMBER') THEN
                    RAISE EXCEPTION 'legal_hold_break_glass_role_denied: requires office_files_maintenance membership'
                        USING ERRCODE = '42501';
                END IF;

                IF p_actor_1 IS NULL OR p_actor_2 IS NULL OR p_actor_1 = p_actor_2 THEN
                    RAISE EXCEPTION 'legal_hold_break_glass_dual_control_required: p_actor_1 and p_actor_2 must be two distinct actors'
                        USING ERRCODE = '42501';
                END IF;

                IF p_ticket_ref IS NULL OR char_length(btrim(p_ticket_ref)) < 6 THEN
                    RAISE EXCEPTION 'legal_hold_break_glass_ticket_required' USING ERRCODE = '22023';
                END IF;

                IF p_attestation_digest IS NULL OR p_attestation_digest !~ '^[0-9a-f]{64}$' THEN
                    RAISE EXCEPTION 'legal_hold_break_glass_attestation_invalid: expected 64-hex SHA-256 digest'
                        USING ERRCODE = '22023';
                END IF;

                SELECT * INTO v_hold
                  FROM files.doc_legal_holds
                 WHERE id = p_hold_id
                   AND (v_is_system OR company_id = v_ctx_company)
                   FOR UPDATE;

                IF NOT FOUND THEN
                    RETURN false;
                END IF;

                IF v_hold.released_at IS NOT NULL THEN
                    RAISE EXCEPTION 'Released legal hold row is permanently immutable' USING ERRCODE = '42501';
                END IF;

                v_reason := 'BREAK_GLASS[' || btrim(p_ticket_ref) || '] actor1=' || p_actor_1::text
                    || ' actor2=' || p_actor_2::text || ' digest=' || p_attestation_digest;

                UPDATE files.doc_legal_holds
                   SET released_at         = now(),
                       released_by_user_id = p_actor_1,
                       release_reason      = v_reason
                 WHERE id = v_hold.id;

                -- Atomically record BOTH actors + ticket + attestation digest in append-only WORM audit row!
                INSERT INTO files.doc_legal_hold_events (
                    company_id, hold_id, event_kind,
                    primary_actor_id, secondary_actor_id,
                    ticket_ref, attestation_digest,
                    previous_hold_until, new_hold_until, reason, occurred_at
                ) VALUES (
                    v_hold.company_id, v_hold.id, 'break_glass_released',
                    p_actor_1, p_actor_2,
                    btrim(p_ticket_ref), p_attestation_digest,
                    v_hold.hold_until, v_hold.hold_until, v_reason, now()
                );

                RETURN true;
            END;
            $$;

            REVOKE ALL ON FUNCTION files.extend_legal_hold_v1(uuid, timestamptz, smallint, text) FROM PUBLIC;
            REVOKE ALL ON FUNCTION files.release_expired_legal_hold_v1(uuid, text) FROM PUBLIC;
            REVOKE ALL ON FUNCTION files.break_glass_release_legal_hold_v1(uuid, uuid, uuid, text, text) FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION files.extend_legal_hold_v1(uuid, timestamptz, smallint, text)
                TO office_files_runtime, office_files_worker;
            GRANT EXECUTE ON FUNCTION files.release_expired_legal_hold_v1(uuid, text)
                TO office_files_runtime, office_files_worker;
            -- L2-22: 2-person break-glass strictly granted to office_files_maintenance ONLY!
            GRANT EXECUTE ON FUNCTION files.break_glass_release_legal_hold_v1(uuid, uuid, uuid, text, text)
                TO office_files_maintenance;

            RESET ROLE;
            REVOKE CREATE ON SCHEMA files FROM org_tree_reader;
        SQL);

        $db->unprepared(<<<'SQL'
            -- =================================================================
            -- 4.2 L2-25: Post-vendor `files.v_ai_dispatches` Hardening
            --     * FAILS CLOSED if files.v_ai_dispatches or files.v_ai_owner_routes is missing (NO silent no-op!)
            --     * Backfills NULL rows AND validates ALL rows (incl. pre-populated non-null rows!) match
            --       their authoritative v_ai_owner_routes company UUID before enabling runtime access!
            --     * Installs trg_v_ai_dispatches_sync_company, sets NOT NULL, and enables 4-policy FORCE RLS.
            -- =================================================================
            CREATE OR REPLACE FUNCTION files.trg_v_ai_dispatches_sync_company()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_route_tenant uuid;
            BEGIN
                SELECT r.tenant_id::uuid INTO v_route_tenant
                  FROM files.v_ai_owner_routes r
                 WHERE r.proposal_id = NEW.proposal_id;

                IF v_route_tenant IS NULL THEN
                    RAISE EXCEPTION 'Cannot resolve company_id/tenant_id for v_ai_dispatches proposal_id %', NEW.proposal_id
                        USING ERRCODE = '23503';
                END IF;

                IF TG_OP = 'UPDATE' AND OLD.company_id IS NOT NULL AND v_route_tenant IS DISTINCT FROM OLD.company_id THEN
                    RAISE EXCEPTION 'Cross-company reassignment of v_ai_dispatches refused (% -> %)',
                        OLD.company_id, v_route_tenant
                        USING ERRCODE = '42501';
                END IF;

                IF NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '') IS NOT NULL
                   AND v_route_tenant <> pg_catalog.current_setting('flexcrm.company_id', true)::uuid
                THEN
                    RAISE EXCEPTION 'Cross-company write into v_ai_dispatches refused'
                        USING ERRCODE = '42501';
                END IF;

                NEW.company_id := v_route_tenant;
                RETURN NEW;
            END;
            $$;

            DO $$
            BEGIN
                IF to_regclass('files.v_ai_dispatches') IS NULL THEN
                    RAISE EXCEPTION 'Required Vaulter vendor table missing: files.v_ai_dispatches (install vaulter-ai schema first)'
                        USING ERRCODE = '42P01';
                END IF;
                IF to_regclass('files.v_ai_owner_routes') IS NULL THEN
                    RAISE EXCEPTION 'Required Vaulter vendor table missing: files.v_ai_owner_routes (install vaulter-ai schema first)'
                        USING ERRCODE = '42P01';
                END IF;

                ALTER TABLE files.v_ai_dispatches ADD COLUMN IF NOT EXISTS company_id uuid;

                -- 1. Backfill NULL company_id from authoritative files.v_ai_owner_routes
                UPDATE files.v_ai_dispatches d
                   SET company_id = r.tenant_id::uuid
                  FROM files.v_ai_owner_routes r
                 WHERE r.proposal_id = d.proposal_id
                   AND d.company_id IS NULL;

                -- 2. L2-25: Validate ALL rows (including pre-populated non-null rows!) match v_ai_owner_routes
                IF EXISTS (
                    SELECT 1
                      FROM files.v_ai_dispatches d
                      LEFT JOIN files.v_ai_owner_routes r
                        ON r.proposal_id = d.proposal_id
                     WHERE d.company_id IS NULL
                        OR r.proposal_id IS NULL
                        OR d.company_id IS DISTINCT FROM r.tenant_id::uuid
                ) THEN
                    RAISE EXCEPTION 'files.v_ai_dispatches validation failed: NULL, orphaned, or company_id-mismatched rows vs files.v_ai_owner_routes'
                        USING ERRCODE = '23514';
                END IF;

                DROP TRIGGER IF EXISTS trg_v_ai_dispatches_sync_company ON files.v_ai_dispatches;
                CREATE TRIGGER trg_v_ai_dispatches_sync_company
                    BEFORE INSERT OR UPDATE OF proposal_id, company_id ON files.v_ai_dispatches
                    FOR EACH ROW
                    EXECUTE FUNCTION files.trg_v_ai_dispatches_sync_company();

                ALTER TABLE files.v_ai_dispatches ALTER COLUMN company_id SET NOT NULL;
                ALTER TABLE files.v_ai_dispatches ENABLE ROW LEVEL SECURITY;
                ALTER TABLE files.v_ai_dispatches FORCE  ROW LEVEL SECURITY;

                DROP POLICY IF EXISTS p_v_ai_dispatches_select ON files.v_ai_dispatches;
                DROP POLICY IF EXISTS p_v_ai_dispatches_insert ON files.v_ai_dispatches;
                DROP POLICY IF EXISTS p_v_ai_dispatches_update ON files.v_ai_dispatches;
                DROP POLICY IF EXISTS p_v_ai_dispatches_delete ON files.v_ai_dispatches;
                DROP POLICY IF EXISTS p_v_ai_dispatches_system ON files.v_ai_dispatches;

                CREATE POLICY p_v_ai_dispatches_select ON files.v_ai_dispatches
                    AS PERMISSIVE FOR SELECT TO office_files_runtime, office_files_worker
                    USING (
                        company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    );

                CREATE POLICY p_v_ai_dispatches_insert ON files.v_ai_dispatches
                    AS PERMISSIVE FOR INSERT TO office_files_runtime, office_files_worker
                    WITH CHECK (
                        company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                        AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    );

                CREATE POLICY p_v_ai_dispatches_update ON files.v_ai_dispatches
                    AS PERMISSIVE FOR UPDATE TO office_files_runtime, office_files_worker
                    USING (
                        company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                        AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    )
                    WITH CHECK (
                        company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                        AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    );

                CREATE POLICY p_v_ai_dispatches_delete ON files.v_ai_dispatches
                    AS PERMISSIVE FOR DELETE TO office_files_runtime, office_files_worker
                    USING (
                        company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                        AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    );

                CREATE POLICY p_v_ai_dispatches_system ON files.v_ai_dispatches
                    AS PERMISSIVE FOR ALL TO office_files_maintenance, office_files_migrator
                    USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            END;
            $$;
        SQL);

        // =====================================================================
        // 5. ENABLE + FORCE RLS (L2-01 Outer ::uuid[] Cast, L2-06 Command-Specific
        //    4-Policy Template A, L2-21 Read-Only ACL Projections for Runtime)
        // =====================================================================
        $db->unprepared(<<<'SQL'
            -- 5.1 files.v_node_ancestors (dual-GUC parity, command-specific SELECT/INSERT/UPDATE/DELETE)
            ALTER TABLE files.v_node_ancestors ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.v_node_ancestors FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_v_node_ancestors_select ON files.v_node_ancestors
                AS PERMISSIVE FOR SELECT TO office_files_runtime, office_files_worker
                USING (
                    tenant_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    AND tenant_id = (SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)
                );

            CREATE POLICY p_v_node_ancestors_insert ON files.v_node_ancestors
                AS PERMISSIVE FOR INSERT TO office_files_runtime, office_files_worker
                WITH CHECK (
                    tenant_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND tenant_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    AND tenant_id = (SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)
                );

            CREATE POLICY p_v_node_ancestors_update ON files.v_node_ancestors
                AS PERMISSIVE FOR UPDATE TO office_files_runtime, office_files_worker
                USING (
                    tenant_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND tenant_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    AND tenant_id = (SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)
                )
                WITH CHECK (
                    tenant_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND tenant_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    AND tenant_id = (SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)
                );

            CREATE POLICY p_v_node_ancestors_delete ON files.v_node_ancestors
                AS PERMISSIVE FOR DELETE TO office_files_runtime, office_files_worker
                USING (
                    tenant_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND tenant_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    AND tenant_id = (SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)
                );

            CREATE POLICY p_v_node_ancestors_system ON files.v_node_ancestors
                AS PERMISSIVE FOR ALL TO office_files_maintenance, office_files_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- 5.2 L2-21: Read-only local projections (`ref_*` & `crm_entity_acl_entries`)
            --     `office_files_runtime` gets SELECT ONLY; writes belong strictly to `office_files_worker`!
            DO $$
            DECLARE
                v_tbl text;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY[
                    'ref_org_users',
                    'ref_acc_roles',
                    'ref_org_companies',
                    'ref_org_departments',
                    'ref_org_members',
                    'crm_entity_acl_entries'
                ] LOOP
                    EXECUTE format('ALTER TABLE files.%I ENABLE ROW LEVEL SECURITY', v_tbl);
                    EXECUTE format('ALTER TABLE files.%I FORCE  ROW LEVEL SECURITY', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON files.%I
                            AS PERMISSIVE FOR SELECT TO office_files_runtime, office_files_worker
                            USING (
                                company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_select', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON files.%I
                            AS PERMISSIVE FOR INSERT TO office_files_worker
                            WITH CHECK (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_worker_insert', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON files.%I
                            AS PERMISSIVE FOR UPDATE TO office_files_worker
                            USING (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                            WITH CHECK (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_worker_update', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON files.%I
                            AS PERMISSIVE FOR DELETE TO office_files_worker
                            USING (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_worker_delete', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON files.%I
                            AS PERMISSIVE FOR ALL TO office_files_maintenance, office_files_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_tbl);
                END LOOP;
            END;
            $$;

            -- 5.3 Command-Specific 4-Policy Template A (L2-01 & L2-06) on document templates & render jobs
            DO $$
            DECLARE
                v_tbl text;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY[
                    'doc_templates',
                    'doc_template_versions',
                    'doc_render_jobs'
                ] LOOP
                    EXECUTE format('ALTER TABLE files.%I ENABLE ROW LEVEL SECURITY', v_tbl);
                    EXECUTE format('ALTER TABLE files.%I FORCE  ROW LEVEL SECURITY', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON files.%I
                            AS PERMISSIVE FOR SELECT TO office_files_runtime, office_files_worker
                            USING (
                                company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_select', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON files.%I
                            AS PERMISSIVE FOR INSERT TO office_files_runtime, office_files_worker
                            WITH CHECK (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_insert', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON files.%I
                            AS PERMISSIVE FOR UPDATE TO office_files_runtime, office_files_worker
                            USING (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                            WITH CHECK (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_update', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON files.%I
                            AS PERMISSIVE FOR DELETE TO office_files_runtime, office_files_worker
                            USING (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_delete', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON files.%I
                            AS PERMISSIVE FOR ALL TO office_files_maintenance, office_files_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_tbl);
                END LOOP;
            END;
            $$;

            -- 5.4 files.doc_legal_holds & files.doc_legal_hold_events (L2-22: SELECT+INSERT ONLY for
            --     runtime/worker on doc_legal_holds; ZERO direct UPDATE/DELETE; extensions & releases
            --     strictly via 3 separately granted SECURITY DEFINER operations!)
            ALTER TABLE files.doc_legal_holds ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.doc_legal_holds FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_doc_legal_holds_select ON files.doc_legal_holds
                AS PERMISSIVE FOR SELECT TO office_files_runtime, office_files_worker
                USING (
                    company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_doc_legal_holds_insert ON files.doc_legal_holds
                AS PERMISSIVE FOR INSERT TO office_files_runtime, office_files_worker
                WITH CHECK (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_doc_legal_holds_no_delete ON files.doc_legal_holds
                AS RESTRICTIVE FOR DELETE TO office_files_runtime, office_files_worker
                USING (false);

            CREATE POLICY p_doc_legal_holds_system ON files.doc_legal_holds
                AS PERMISSIVE FOR ALL TO office_files_maintenance, office_files_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            ALTER TABLE files.doc_legal_hold_events ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.doc_legal_hold_events FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_doc_legal_hold_events_select ON files.doc_legal_hold_events
                AS PERMISSIVE FOR SELECT TO office_files_runtime, office_files_worker
                USING (
                    company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_doc_legal_hold_events_system ON files.doc_legal_hold_events
                AS PERMISSIVE FOR ALL TO office_files_maintenance, office_files_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- Least-privilege DML grants (L2-21 SELECT-only projections for runtime;
            -- L2-22 ZERO direct UPDATE/DELETE on doc_legal_holds & WORM SELECT-only doc_legal_hold_events;
            -- L2-37 full archiver/replicator reads + default privileges for owner AND migrator)
            REVOKE ALL ON ALL TABLES IN SCHEMA files FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA files TO office_files_runtime, office_files_worker;

            -- L2-21: Runtime role consumes projections READ-ONLY; worker owns projection updates
            REVOKE INSERT, UPDATE, DELETE, TRUNCATE
                ON files.ref_org_users,
                   files.ref_acc_roles,
                   files.ref_org_companies,
                   files.ref_org_departments,
                   files.ref_org_members,
                   files.crm_entity_acl_entries
                FROM office_files_runtime;

            -- L2-22: Revoke ALL direct UPDATE/DELETE/TRUNCATE on doc_legal_holds from runtime & worker
            -- (extensions & releases execute strictly via extend_legal_hold_v1 / release_expired_legal_hold_v1 /
            -- break_glass_release_legal_hold_v1!)
            REVOKE UPDATE, DELETE, TRUNCATE ON files.doc_legal_holds
                FROM office_files_runtime, office_files_worker;
            REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON files.doc_legal_hold_events
                FROM office_files_runtime, office_files_worker;

            REVOKE TRUNCATE ON ALL TABLES IN SCHEMA files FROM office_files_runtime, office_files_worker;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA files TO office_files_runtime, office_files_worker;

            -- L2-37: Archiver & logical replicator read grants + future objects (owner AND migrator)
            GRANT SELECT ON ALL TABLES IN SCHEMA files TO flexcrm_archiver, flexcrm_replicator;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA files TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE office_files_owner IN SCHEMA files
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE office_files_owner IN SCHEMA files
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE office_files_migrator IN SCHEMA files
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE office_files_migrator IN SCHEMA files
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
        SQL);
    }

    public function down(): void
    {
        $conn = $this->getConnection() ?? (string) config('database.default');
        $this->assertDisposableDownAllowed($conn);

        $db = DB::connection($conn);
        $db->unprepared(<<<'SQL'
            -- R2-44: Tear down files.v_ai_dispatches host hardening cleanly in exact dependency order:
            --   1. Drop trigger trg_v_ai_dispatches_sync_company FIRST
            --   2. Drop trigger function files.trg_v_ai_dispatches_sync_company() SECOND
            --   3. Explicitly drop host-added RLS policies, disable RLS, and drop host-added company_id
            DO $$
            BEGIN
                IF to_regclass('files.v_ai_dispatches') IS NOT NULL THEN
                    DROP TRIGGER IF EXISTS trg_v_ai_dispatches_sync_company ON files.v_ai_dispatches;
                END IF;
            END;
            $$;
            DROP FUNCTION IF EXISTS files.trg_v_ai_dispatches_sync_company();

            DO $$
            BEGIN
                IF to_regclass('files.v_ai_dispatches') IS NOT NULL THEN
                    DROP POLICY IF EXISTS p_v_ai_dispatches_select ON files.v_ai_dispatches;
                    DROP POLICY IF EXISTS p_v_ai_dispatches_insert ON files.v_ai_dispatches;
                    DROP POLICY IF EXISTS p_v_ai_dispatches_update ON files.v_ai_dispatches;
                    DROP POLICY IF EXISTS p_v_ai_dispatches_delete ON files.v_ai_dispatches;
                    DROP POLICY IF EXISTS p_v_ai_dispatches_system ON files.v_ai_dispatches;
                    ALTER TABLE files.v_ai_dispatches NO FORCE ROW LEVEL SECURITY;
                    ALTER TABLE files.v_ai_dispatches DISABLE  ROW LEVEL SECURITY;
                    ALTER TABLE files.v_ai_dispatches DROP COLUMN IF EXISTS company_id;
                END IF;
            END;
            $$;

            DROP FUNCTION IF EXISTS files.break_glass_release_legal_hold_v1(uuid, uuid, uuid, text, text);
            DROP FUNCTION IF EXISTS files.release_expired_legal_hold_v1(uuid, text);
            DROP FUNCTION IF EXISTS files.extend_legal_hold_v1(uuid, timestamptz, smallint, text);
            DROP TABLE IF EXISTS files.doc_legal_hold_events;
            DROP FUNCTION IF EXISTS files.trg_doc_legal_hold_events_worm();
            DROP TABLE IF EXISTS files.doc_legal_holds;
            DROP FUNCTION IF EXISTS files.trg_doc_legal_holds_enforce();
            DROP TABLE IF EXISTS files.doc_render_jobs;
            ALTER TABLE IF EXISTS files.doc_templates DROP CONSTRAINT IF EXISTS fk_doc_templates_active_version;
            DROP TABLE IF EXISTS files.doc_template_versions;
            DROP TABLE IF EXISTS files.doc_templates;
            DROP TABLE IF EXISTS files.crm_entity_acl_entries;
            DROP TABLE IF EXISTS files.ref_org_members;
            DROP TABLE IF EXISTS files.ref_org_departments;
            DROP TABLE IF EXISTS files.ref_org_companies;
            DROP TABLE IF EXISTS files.ref_acc_roles;
            DROP TABLE IF EXISTS files.ref_org_users;
            DROP TABLE IF EXISTS files.v_node_ancestors;
        SQL);
    }

    private function assertDisposableDownAllowed(string $connection): void
    {
        $env = (string) config('app.env');
        $host = (string) config("database.connections.{$connection}.host");
        $database = (string) config("database.connections.{$connection}.database");
        $allowHosts = (array) config('flexcrm.guards.destructive_host_allowlist', ['127.0.0.1', 'localhost', 'postgres']);
        $confirmToken = (string) config('flexcrm.guards.confirm_destructive_db', '');

        $okEnv = in_array($env, ['local', 'testing', 'staging'], true);
        $okHost = in_array($host, $allowHosts, true);
        $okDisposableDb = str_starts_with($database, 'flexcrm_test_')
            || str_starts_with($database, 'template_flexcrm_build_')
            || str_starts_with($database, 'flexcrm_sim_');
        $okConfirm = $confirmToken !== '' && hash_equals($database, $confirmToken);

        if (! ($okEnv && $okHost && $okDisposableDb && $okConfirm)) {
            throw new \RuntimeException(
                "4-factor TestResourceGuard refused down() on [{$env}@{$host}/{$database}]."
            );
        }
    }
};
