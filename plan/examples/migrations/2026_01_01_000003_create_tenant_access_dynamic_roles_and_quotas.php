<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reference Laravel 13.44+ Migration (Tenant DB `acc_<hex>` — Schema `access`).
 *
 * Scope:
 *  - Dynamic Hybrid RBAC/ABAC tables (`acc_roles`, `acc_role_permissions`,
 *    `acc_user_role_assignments` with immutable principal/company/role, cross-company custom role
 *    guard `R2-48`, and non-expiring last-owner guard `L2-14`,
 *    `acc_active_role_sessions` DSD `UNIQUE(session_key, channel)` + composite assignment FK `L2-13`,
 *    `acc_resource_acls`, `acc_node_ancestors`, `acc_epoch_fence` Tx1 `FOR SHARE` fence).
 *  - Unified Class C entity cap counters (`numeric(38,0)`, `R2-46`): company-scoped
 *    `access.acc_quota_counters` (no zero-UUID sentinel) + account-wide
 *    `access.acc_account_quota_counters` (`L2-27`), mutated atomically via
 *    `pg_try_advisory_xact_lock` + PG 19 `ON CONFLICT DO SELECT FOR UPDATE`.
 *  - Canonical narrow `SECURITY DEFINER` helpers (`access.init_tenant_tx_ctx_v1` 9-arg verifying
 *    opaque `p_resource_ref` `pg:<uuid>` and setting all 7 `flexcrm.*` GUCs; hardened 8-arg
 *    `access.verify_epoch_fence_v1`; `numeric(38,0)` allowlist-guarded `access.consume_entity_quota_v1`
 *    & `access.consume_account_quota_v1`) installed strictly inside the privileged DBA bootstrap step
 *    (`flexcrm_bootstrap_admin`, `L2-02`) BEFORE cell migrator creates triggers as `crm_core_owner`,
 *    and granted to all 4 tenant cell roles with 0 raw `access.*` table DML (`L2-03`, `L2-04`, `L2-05`,
 *    `L2-10`, `L2-27`, `R2-46`, `R2-48`).
 *  - Command-specific 4-policy Template A & Split Template B with outer `::uuid[]` cast (`L2-01`, `L2-06`).
 *  - Note: The 7 native `access.azg_*` AzGuard tables are installed via host wrapper
 *    (`packman.schema.auto_load_migrations = false`, `PR-A2`) and synced strictly via PHP API.
 *
 * @see plan/specs/ddl/02-org-and-access.md
 * @see plan/decisions/03-access-roles-tariffs.md (ADR-019, ADR-022, ADR-023, ADR-026)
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

            CREATE SCHEMA IF NOT EXISTS access AUTHORIZATION crm_core_owner;
            REVOKE ALL ON SCHEMA access FROM PUBLIC;
            -- L2-04 / L2-10 / L2-27: Grant USAGE on schema `access` to all 4 tenant cell roles so they
            -- can invoke narrow SECURITY DEFINER helpers (0 raw `access.*` table grants to other cells!).
            GRANT USAGE ON SCHEMA access
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator,
                   office_files_runtime, office_files_worker,
                   comms_social_runtime, comms_social_worker,
                   ai_gateway_runtime, ai_gateway_worker,
                   org_tree_reader, flexcrm_archiver, flexcrm_replicator;

            -- Pure IMMUTABLE PARALLEL SAFE scope-rank helper (no SECURITY DEFINER / no SET search_path)
            CREATE OR REPLACE FUNCTION access.scope_rank(p_scope varchar)
            RETURNS smallint
            LANGUAGE sql
            IMMUTABLE
            PARALLEL SAFE
            AS $$
                SELECT CASE p_scope
                    WHEN 'none'            THEN 0::smallint
                    WHEN 'own'             THEN 10::smallint
                    WHEN 'coassignee'      THEN 20::smallint
                    WHEN 'department'      THEN 30::smallint
                    WHEN 'department_tree' THEN 40::smallint
                    WHEN 'company'         THEN 50::smallint
                    WHEN 'holding_subtree' THEN 60::smallint
                    WHEN 'holding_all'     THEN 70::smallint
                    ELSE -1::smallint
                END;
            $$;
        SQL);

        // 1. access.acc_roles (system roles company_id IS NULL + custom company roles)
        $schema->create('access.acc_roles', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id')->nullable(); // Logical ref to org.org_companies.id (V3)
            $table->string('code', 64);
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->string('azguard_panel', 64)->default('crm');
            $table->boolean('is_system')->default(false);
            $table->boolean('is_archived')->default(false);
            $table->uuid('cloned_from_role_id')->nullable();
            $table->bigInteger('role_revision')->default(1);
            $table->string('scope_ceiling', 24);
            $table->smallInteger('hierarchy_rank')->default(100);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('deleted_at')->nullable();

            $table->foreign('cloned_from_role_id', 'fk_acc_roles_cloned_from')
                ->references('id')->on('access.acc_roles')->nullOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE access.acc_roles
                ADD CONSTRAINT chk_acc_roles_code
                    CHECK (code ~ '^[a-z][a-z0-9_]{1,63}$'),
                ADD CONSTRAINT chk_acc_roles_system_invariants
                    CHECK (NOT is_system OR (company_id IS NULL AND NOT is_archived AND deleted_at IS NULL)),
                ADD CONSTRAINT chk_acc_roles_scope_ceiling
                    CHECK (scope_ceiling IN (
                        'none', 'own', 'coassignee', 'department',
                        'department_tree', 'company', 'holding_subtree', 'holding_all'
                    )),
                ADD CONSTRAINT chk_acc_roles_revision
                    CHECK (role_revision >= 1),
                ADD CONSTRAINT chk_acc_roles_hierarchy
                    CHECK (hierarchy_rank BETWEEN 0 AND 1000);

            CREATE UNIQUE INDEX uq_acc_roles_system_code
                ON access.acc_roles (code)
                WHERE company_id IS NULL AND deleted_at IS NULL;

            CREATE UNIQUE INDEX uq_acc_roles_company_code
                ON access.acc_roles (company_id, code)
                WHERE company_id IS NOT NULL AND deleted_at IS NULL;
        SQL);

        // 2. access.acc_role_permissions (denormalized company_id synced by trigger; bans ai.*/wildcards)
        $schema->create('access.acc_role_permissions', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('role_id');
            $table->uuid('company_id')->nullable();
            $table->string('module_key', 48);
            $table->string('entity_key', 64);
            $table->string('action', 48);
            $table->string('permission_key', 160);
            $table->text('effect')->default('allow');
            $table->string('data_scope', 24);
            $table->jsonb('stage_scope_json')->nullable();
            $table->jsonb('field_policy_json')->default(DB::raw("'{}'::jsonb"));
            $table->jsonb('condition_json')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('role_id', 'fk_acc_role_permissions_role')
                ->references('id')->on('access.acc_roles')->cascadeOnDelete();

            $table->unique(['role_id', 'permission_key'], 'uq_acc_role_permissions_pair');
            $table->index(['role_id', 'module_key', 'entity_key'], 'idx_acc_role_permissions_lookup');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE access.acc_role_permissions
                ADD CONSTRAINT chk_acc_role_perms_key_no_wildcards
                    CHECK (
                        permission_key ~ '^[a-z][a-z0-9_]*(\.[a-z0-9_]+){1,4}$'
                        AND permission_key NOT IN ('ai.*', 'ai.**')
                        AND permission_key !~ '\*'
                    ),
                ADD CONSTRAINT chk_acc_role_perms_effect
                    CHECK (effect IN ('allow', 'deny')),
                ADD CONSTRAINT chk_acc_role_perms_data_scope
                    CHECK (data_scope IN (
                        'none', 'own', 'coassignee', 'department',
                        'department_tree', 'company', 'holding_subtree', 'holding_all'
                    )),
                ADD CONSTRAINT chk_acc_role_perms_fls_object
                    CHECK (jsonb_typeof(field_policy_json) = 'object');
        SQL);

        // 3. access.acc_user_role_assignments
        $schema->create('access.acc_user_role_assignments', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->text('principal_type');
            $table->uuid('principal_id');
            $table->uuid('role_id');
            $table->uuid('company_id');
            $table->uuid('department_id')->nullable(); // Logical ref to org.org_departments.id (V3)
            $table->boolean('is_default')->default(false);
            $table->timestampTz('expires_at')->nullable();
            $table->text('origin')->default('manual');
            $table->uuid('granted_by_principal_id')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->jsonb('meta')->default(DB::raw("'{}'::jsonb"));
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('role_id', 'fk_acc_ura_role')
                ->references('id')->on('access.acc_roles')->restrictOnDelete();

            // L2-13: Composite unique target tying session assignment, company, principal, and role together
            $table->unique(
                ['id', 'company_id', 'principal_type', 'principal_id', 'role_id'],
                'uq_acc_ura_session_binding'
            );
            $table->index(['company_id', 'principal_type', 'principal_id'], 'idx_acc_ura_principal');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE access.acc_user_role_assignments
                ADD CONSTRAINT chk_acc_ura_principal_type
                    CHECK (principal_type IN ('user', 'api_key', 'agent', 'service', 'ai_agent')),
                ADD CONSTRAINT chk_acc_ura_origin
                    CHECK (origin IN ('manual', 'system_bootstrap', 'provisioning', 'sso_sync', 'delegation')),
                ADD CONSTRAINT chk_acc_ura_default_not_revoked
                    CHECK (NOT (is_default AND revoked_at IS NOT NULL)),
                ADD CONSTRAINT chk_acc_ura_api_key_pinned
                    CHECK (principal_type <> 'api_key' OR revoked_at IS NOT NULL OR is_default);

            CREATE UNIQUE INDEX uq_acc_ura_active_assignment
                ON access.acc_user_role_assignments (
                    company_id,
                    principal_type,
                    principal_id,
                    role_id,
                    COALESCE(department_id, '00000000-0000-0000-0000-000000000000'::uuid)
                )
                WHERE revoked_at IS NULL;

            CREATE UNIQUE INDEX uq_acc_ura_single_default
                ON access.acc_user_role_assignments (company_id, principal_type, principal_id)
                WHERE is_default = true AND revoked_at IS NULL;

            -- Pinned api_key: strictly 1 active role per API key across company
            CREATE UNIQUE INDEX uq_acc_ura_api_key_single_active
                ON access.acc_user_role_assignments (company_id, principal_id)
                WHERE principal_type = 'api_key' AND revoked_at IS NULL;
        SQL);

        // 4. access.acc_active_role_sessions (ANSI/INCITS 359 DSD |active_roles| = 1)
        $schema->create('access.acc_active_role_sessions', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->string('session_key', 128);
            $table->text('channel');
            $table->text('principal_type');
            $table->uuid('principal_id');
            $table->uuid('company_id');
            $table->uuid('active_role_id');
            $table->uuid('assignment_id');
            $table->bigInteger('bound_role_revision')->default(1);
            $table->bigInteger('session_epoch')->default(1);
            $table->timestampTz('switched_at')->useCurrent();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('last_seen_at')->useCurrent();
            $table->timestampTz('invalidated_at')->nullable();
            $table->text('invalidation_reason')->nullable();
            $table->jsonb('client_meta')->default(DB::raw("'{}'::jsonb"));

            $table->foreign('active_role_id', 'fk_acc_ars_role')
                ->references('id')->on('access.acc_roles')->restrictOnDelete();

            // L2-13: Authoritative one-session-per-(session_key, channel) key for ANSI/INCITS 359 DSD
            $table->unique(['session_key', 'channel'], 'uq_acc_ars_session_channel');
            $table->index(['company_id', 'principal_type', 'principal_id'], 'idx_acc_ars_principal');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE access.acc_active_role_sessions
                -- L2-13: Composite FK guarantees (assignment_id, company_id, principal_type, principal_id, active_role_id) agree
                ADD CONSTRAINT fk_acc_ars_assignment_bound
                    FOREIGN KEY (assignment_id, company_id, principal_type, principal_id, active_role_id)
                    REFERENCES access.acc_user_role_assignments (id, company_id, principal_type, principal_id, role_id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_acc_ars_channel
                    CHECK (channel IN ('web_session', 'api_key', 'oauth_token', 'ws_reverb', 'mcp_session', 'queue_job')),
                ADD CONSTRAINT chk_acc_ars_principal_type
                    CHECK (principal_type IN ('user', 'api_key', 'agent', 'service', 'ai_agent')),
                ADD CONSTRAINT chk_acc_ars_role_rev
                    CHECK (bound_role_revision >= 1),
                ADD CONSTRAINT chk_acc_ars_epoch
                    CHECK (session_epoch >= 1),
                ADD CONSTRAINT chk_acc_ars_invalidation_reason
                    CHECK (
                        invalidation_reason IS NULL
                        OR invalidation_reason IN ('assignment_revoked', 'role_archived', 'role_deleted', 'admin_force_logout')
                    );

            CREATE INDEX idx_acc_ars_active_assignment
                ON access.acc_active_role_sessions (assignment_id)
                WHERE invalidated_at IS NULL;

            CREATE INDEX idx_acc_ars_active_role
                ON access.acc_active_role_sessions (active_role_id)
                WHERE invalidated_at IS NULL;
        SQL);

        // 5. access.acc_resource_acls
        $schema->create('access.acc_resource_acls', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->string('resource_type', 48);
            $table->uuid('resource_id');
            $table->string('subject_type', 24);
            $table->uuid('subject_id');
            $table->string('access_level', 24);
            $table->uuid('granted_by');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(
                ['company_id', 'resource_type', 'resource_id', 'subject_type', 'subject_id'],
                'uq_acc_resource_acls_entry'
            );
            $table->index(
                ['company_id', 'subject_type', 'subject_id', 'resource_type'],
                'idx_acc_resource_acls_subject'
            );
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE access.acc_resource_acls
                ADD CONSTRAINT chk_acc_resource_acls_subject_type
                    CHECK (subject_type IN ('user', 'role', 'department', 'group'));
        SQL);

        // 6. access.acc_node_ancestors
        $schema->create('access.acc_node_ancestors', static function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->string('resource_type', 48);
            $table->uuid('ancestor_id');
            $table->uuid('descendant_id');
            $table->smallInteger('depth');

            $table->primary(['company_id', 'resource_type', 'ancestor_id', 'descendant_id'], 'pk_acc_node_ancestors');
            $table->index(['company_id', 'resource_type', 'descendant_id'], 'idx_acc_node_ancestors_desc');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE access.acc_node_ancestors
                ADD CONSTRAINT chk_acc_node_ancestors_depth
                    CHECK (depth >= 0 AND (depth = 0) = (ancestor_id = descendant_id));
        SQL);

        // 7. access.acc_epoch_fence (Tx1 single indexed FOR SHARE revalidation — zero 2nd AzGuard DB conn)
        $schema->create('access.acc_epoch_fence', static function (Blueprint $table): void {
            $table->text('principal_type');
            $table->uuid('principal_id');
            $table->uuid('company_id');
            $table->bigInteger('access_epoch')->default(1);
            $table->bigInteger('org_scope_epoch')->default(1);
            $table->bigInteger('role_revision')->default(1);
            $table->bigInteger('azg_panel_version')->default(0);
            $table->bigInteger('azg_subject_revision')->default(0);
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['company_id', 'principal_type', 'principal_id'], 'pk_acc_epoch_fence');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE access.acc_epoch_fence
                ADD CONSTRAINT chk_acc_epoch_fence_principal
                    CHECK (principal_type IN ('user', 'api_key', 'agent', 'service', 'ai_agent')),
                ADD CONSTRAINT chk_acc_epoch_fence_values
                    CHECK (
                        access_epoch >= 1
                        AND org_scope_epoch >= 1
                        AND role_revision >= 1
                        AND azg_panel_version >= 0
                        AND azg_subject_revision >= 0
                    );
        SQL);

        // 8. access.acc_quota_counters (Company-scoped Class C Cap Counters — L2-27 no zero-UUID, R2-46 numeric(38,0))
        $schema->create('access.acc_quota_counters', static function (Blueprint $table): void {
            $table->uuid('company_id'); // Strictly active L2 company_id (account-wide counters live in acc_account_quota_counters)
            $table->string('metric_key', 64);
            $table->decimal('current_count', 38, 0)->default(0);
            $table->timestampTz('reconciled_at')->nullable();
            $table->decimal('last_drift_delta', 38, 0)->default(0);
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['company_id', 'metric_key'], 'pk_acc_quota_counters');
        });

        // 8b. access.acc_account_quota_counters (Explicit account-wide Class C counters — L2-27, R2-46 numeric(38,0))
        $schema->create('access.acc_account_quota_counters', static function (Blueprint $table): void {
            $table->string('metric_key', 64)->primary();
            $table->decimal('current_count', 38, 0)->default(0);
            $table->timestampTz('reconciled_at')->nullable();
            $table->decimal('last_drift_delta', 38, 0)->default(0);
            $table->timestampTz('updated_at')->useCurrent();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE access.acc_quota_counters
                ADD CONSTRAINT chk_acc_quota_counters_nonneg
                    CHECK (current_count >= 0),
                ADD CONSTRAINT chk_acc_quota_counters_no_zero_sentinel
                    CHECK (company_id <> '00000000-0000-0000-0000-000000000000'::uuid);

            ALTER TABLE access.acc_account_quota_counters
                ADD CONSTRAINT chk_acc_account_quota_counters_nonneg
                    CHECK (current_count >= 0);
        SQL);

        // =====================================================================
        // 9. Mandatory Guard Triggers & Cross-Cell / Tx0-Tx1 SECURITY DEFINER Helpers
        //    (L2-02 privileged DBA bootstrap; L2-03/L2-04/L2-05 canonical 9-arg
        //    init_tenant_tx_ctx_v1; L2-10 hardened verify_epoch_fence_v1; L2-27/R2-46
        //    numeric(38,0) allowlist-guarded quota consumers; R2-48 cross-company role guard)
        // =====================================================================
        $db->unprepared(<<<'SQL'
            -- Narrow DML grants for `org_tree_reader` (documented write exceptions L2-37:
            -- access triggers + narrow SECURITY DEFINER quota/fence/Tx0-Tx1 helpers ONLY)
            GRANT SELECT, UPDATE ON access.acc_roles, access.acc_active_role_sessions TO org_tree_reader;
            GRANT SELECT, INSERT, UPDATE ON access.acc_epoch_fence, access.acc_quota_counters, access.acc_account_quota_counters TO org_tree_reader;
            GRANT SELECT ON access.acc_user_role_assignments, access.acc_role_permissions TO org_tree_reader;

            -- Optional AzGuard authority revision tables (when AzGuard schema set is installed)
            DO $$
            BEGIN
                IF to_regclass('access.azg_panel_state') IS NOT NULL THEN
                    GRANT SELECT ON access.azg_panel_state TO org_tree_reader;
                END IF;
                IF to_regclass('access.azg_subject_revisions') IS NOT NULL THEN
                    GRANT SELECT ON access.azg_subject_revisions TO org_tree_reader;
                END IF;
            END;
            $$;

            -- 9.1 Protect system roles & bump role_revision on custom role edits
            CREATE OR REPLACE FUNCTION access.trg_acc_roles_protect_system()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.is_system THEN
                        RAISE EXCEPTION 'system_role_immutable: cannot delete system role %', OLD.code
                            USING ERRCODE = '42501';
                    END IF;
                    RETURN OLD;
                END IF;

                IF OLD.is_system AND pg_catalog.current_setting('flexcrm.company_mode', true) <> 'system' THEN
                    IF NEW.code IS DISTINCT FROM OLD.code
                        OR NEW.company_id IS DISTINCT FROM OLD.company_id
                        OR NEW.is_system IS DISTINCT FROM OLD.is_system
                        OR NEW.is_archived IS DISTINCT FROM OLD.is_archived
                        OR NEW.deleted_at IS DISTINCT FROM OLD.deleted_at
                        OR NEW.scope_ceiling IS DISTINCT FROM OLD.scope_ceiling
                    THEN
                        RAISE EXCEPTION 'system_role_immutable: clone-to-customize required for %', OLD.code
                            USING ERRCODE = '42501';
                    END IF;
                END IF;

                NEW.role_revision := OLD.role_revision + 1;
                NEW.updated_at := clock_timestamp();
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER acc_roles_protect_system_trg
                BEFORE UPDATE OR DELETE ON access.acc_roles
                FOR EACH ROW
                EXECUTE FUNCTION access.trg_acc_roles_protect_system();

            -- 9.1b L2-14: Immutable company_id, principal_type, principal_id, role_id on acc_user_role_assignments
            CREATE OR REPLACE FUNCTION access.trg_acc_ura_immutable_identity()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF NEW.company_id IS DISTINCT FROM OLD.company_id
                   OR NEW.principal_type IS DISTINCT FROM OLD.principal_type
                   OR NEW.principal_id IS DISTINCT FROM OLD.principal_id
                   OR NEW.role_id IS DISTINCT FROM OLD.role_id
                THEN
                    RAISE EXCEPTION 'ura_identity_immutable: transfer role assignments via revoke-and-create'
                        USING ERRCODE = '23514';
                END IF;
                NEW.updated_at := clock_timestamp();
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER acc_ura_immutable_identity_trg
                BEFORE UPDATE ON access.acc_user_role_assignments
                FOR EACH ROW
                EXECUTE FUNCTION access.trg_acc_ura_immutable_identity();
        SQL);

        $bootstrapDb->unprepared(<<<'SQL'
            -- Privileged DBA bootstrap step (flexcrm_bootstrap_admin): install org_tree_reader-owned
            -- SECURITY DEFINER trigger functions and narrow cross-cell helpers, then GRANT EXECUTE to
            -- crm_core_owner/crm_core_migrator BEFORE cell migrator creates triggers as crm_core_owner (L2-02).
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

            GRANT CREATE ON SCHEMA access TO org_tree_reader;
            SET LOCAL ROLE org_tree_reader;

            -- 9.2 Invalidate active role sessions on role archive / soft-delete
            CREATE OR REPLACE FUNCTION access.trg_acc_roles_invalidate_sessions()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, access, pg_temp
            AS $$
            DECLARE
                v_reason text;
            BEGIN
                IF (NEW.is_archived AND NOT OLD.is_archived) OR (NEW.deleted_at IS NOT NULL AND OLD.deleted_at IS NULL) THEN
                    v_reason := CASE WHEN NEW.deleted_at IS NOT NULL THEN 'role_deleted' ELSE 'role_archived' END;

                    UPDATE access.acc_active_role_sessions
                       SET invalidated_at = clock_timestamp(),
                           invalidation_reason = v_reason,
                           session_epoch = session_epoch + 1
                     WHERE active_role_id = NEW.id
                       AND invalidated_at IS NULL;
                END IF;
                RETURN NEW;
            END;
            $$;

            -- 9.2b R2-48: Prevent changing acc_roles.company_id in a way that strands cross-company assignments
            CREATE OR REPLACE FUNCTION access.trg_acc_roles_check_company_change()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, access, pg_temp
            AS $$
            BEGIN
                IF NEW.company_id IS DISTINCT FROM OLD.company_id AND NEW.company_id IS NOT NULL THEN
                    IF EXISTS (
                        SELECT 1
                          FROM access.acc_user_role_assignments a
                         WHERE a.role_id = NEW.id
                           AND a.company_id IS DISTINCT FROM NEW.company_id
                    ) THEN
                        RAISE EXCEPTION 'role_company_change_denied: role % has assignments in other companies (R2-48)', NEW.id
                            USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;

            -- 9.2c R2-48: Cross-company custom role assignment guard on acc_user_role_assignments
            --      Referenced role_id MUST either have company_id IS NULL (global system/account role)
            --      OR acc_roles.company_id = NEW.company_id (same company)!
            CREATE OR REPLACE FUNCTION access.trg_acc_ura_check_role_company()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, access, pg_temp
            AS $$
            DECLARE
                v_role access.acc_roles%ROWTYPE;
            BEGIN
                SELECT * INTO v_role
                  FROM access.acc_roles
                 WHERE id = NEW.role_id
                   FOR SHARE;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'role_not_found: %', NEW.role_id
                        USING ERRCODE = '23503';
                END IF;

                IF v_role.company_id IS NOT NULL AND v_role.company_id IS DISTINCT FROM NEW.company_id THEN
                    RAISE EXCEPTION 'ura_cross_company_role_denied: custom role % belongs to company %, cannot assign in company % (R2-48)',
                        NEW.role_id, v_role.company_id, NEW.company_id
                        USING ERRCODE = '23514';
                END IF;

                IF TG_OP = 'INSERT' AND (v_role.deleted_at IS NOT NULL OR v_role.is_archived) THEN
                    RAISE EXCEPTION 'ura_inactive_role_denied: cannot assign archived/deleted role %', NEW.role_id
                        USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$;

            -- 9.3 Guard role permissions (system lock, scope_ceiling, company_id sync, role_revision + fence bump)
            CREATE OR REPLACE FUNCTION access.trg_acc_role_permissions_guard()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, access, pg_temp
            AS $$
            DECLARE
                v_role access.acc_roles%ROWTYPE;
                v_role_id uuid;
            BEGIN
                v_role_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.role_id ELSE NEW.role_id END;

                SELECT * INTO v_role FROM access.acc_roles WHERE id = v_role_id FOR SHARE;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'role_not_found: %', v_role_id USING ERRCODE = '23503';
                END IF;

                IF v_role.is_system AND pg_catalog.current_setting('flexcrm.company_mode', true) <> 'system' THEN
                    RAISE EXCEPTION 'system_role_permissions_immutable: %', v_role.code USING ERRCODE = '42501';
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    IF access.scope_rank(NEW.data_scope) > access.scope_rank(v_role.scope_ceiling) THEN
                        RAISE EXCEPTION 'data_scope % exceeds role scope_ceiling %', NEW.data_scope, v_role.scope_ceiling
                            USING ERRCODE = '23514';
                    END IF;
                    NEW.company_id := v_role.company_id;
                    NEW.updated_at := clock_timestamp();
                END IF;

                UPDATE access.acc_roles
                   SET role_revision = role_revision + 1,
                       updated_at = clock_timestamp()
                 WHERE id = v_role_id;

                -- Advance acc_epoch_fence for all active principals holding this role
                UPDATE access.acc_epoch_fence f
                   SET access_epoch = f.access_epoch + 1,
                       updated_at = clock_timestamp()
                  FROM access.acc_user_role_assignments a
                 WHERE a.role_id = v_role_id
                   AND a.revoked_at IS NULL
                   AND f.company_id = a.company_id
                   AND f.principal_type = a.principal_type
                   AND f.principal_id = a.principal_id;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$;

            -- 9.4 L2-14: Concurrency-safe DEFERRED last-owner lockout guard requiring >= 1 non-expiring owner
            CREATE OR REPLACE FUNCTION access.trg_acc_ura_prevent_last_owner()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, access, org, pg_temp
            AS $$
            DECLARE
                v_company_id          uuid;
                v_owner_role_id       uuid;
                v_company_deleted     boolean;
                v_non_expiring_owners bigint;
            BEGIN
                SELECT id INTO v_owner_role_id
                  FROM access.acc_roles
                 WHERE is_system = true AND code = 'company_owner'
                 LIMIT 1;

                IF v_owner_role_id IS NULL THEN
                    RETURN NULL;
                END IF;

                IF TG_OP = 'INSERT' THEN
                    IF NEW.role_id <> v_owner_role_id OR NEW.expires_at IS NULL THEN
                        RETURN NULL;
                    END IF;
                    v_company_id := NEW.company_id;
                ELSE
                    IF OLD.role_id <> v_owner_role_id AND (TG_OP = 'DELETE' OR NEW.role_id <> v_owner_role_id) THEN
                        RETURN NULL;
                    END IF;
                    v_company_id := OLD.company_id;
                END IF;

                -- Serialize concurrent last-owner mutations per company
                PERFORM pg_catalog.pg_advisory_xact_lock(
                    pg_catalog.hashtextextended('acc:owner_lockout:' || v_company_id::text, 0)
                );

                SELECT (deleted_at IS NOT NULL) INTO v_company_deleted
                  FROM org.org_companies
                 WHERE id = v_company_id;

                IF COALESCE(v_company_deleted, true) THEN
                    RETURN NULL;
                END IF;

                -- Require >= 1 non-expiring active company_owner (prevents silent sole-owner expiry lockout)
                SELECT count(DISTINCT a.principal_id) INTO v_non_expiring_owners
                  FROM access.acc_user_role_assignments a
                 WHERE a.company_id = v_company_id
                   AND a.principal_type = 'user'
                   AND a.role_id = v_owner_role_id
                   AND a.revoked_at IS NULL
                   AND a.expires_at IS NULL;

                IF v_non_expiring_owners < 1 THEN
                    RAISE EXCEPTION 'lockout_prevented.last_company_owner: company % requires >= 1 non-expiring active company_owner', v_company_id
                        USING ERRCODE = 'P0001';
                END IF;

                RETURN NULL;
            END;
            $$;

            -- 9.5 L2-14: Bump acc_epoch_fence on BOTH old & new principal tuples and invalidate sessions
            CREATE OR REPLACE FUNCTION access.trg_acc_ura_change()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, access, pg_temp
            AS $$
            BEGIN
                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    INSERT INTO access.acc_epoch_fence (company_id, principal_type, principal_id, access_epoch, updated_at)
                    VALUES (NEW.company_id, NEW.principal_type, NEW.principal_id, 1, clock_timestamp())
                    ON CONFLICT (company_id, principal_type, principal_id)
                    DO UPDATE SET access_epoch = access.acc_epoch_fence.access_epoch + 1,
                                  updated_at = clock_timestamp();
                END IF;

                IF TG_OP = 'DELETE'
                   OR (TG_OP = 'UPDATE' AND (
                       OLD.company_id IS DISTINCT FROM NEW.company_id
                       OR OLD.principal_type IS DISTINCT FROM NEW.principal_type
                       OR OLD.principal_id IS DISTINCT FROM NEW.principal_id
                   ))
                THEN
                    INSERT INTO access.acc_epoch_fence (company_id, principal_type, principal_id, access_epoch, updated_at)
                    VALUES (OLD.company_id, OLD.principal_type, OLD.principal_id, 1, clock_timestamp())
                    ON CONFLICT (company_id, principal_type, principal_id)
                    DO UPDATE SET access_epoch = access.acc_epoch_fence.access_epoch + 1,
                                  updated_at = clock_timestamp();
                END IF;

                IF TG_OP = 'UPDATE' AND (
                    (OLD.revoked_at IS NULL AND NEW.revoked_at IS NOT NULL)
                    OR OLD.role_id IS DISTINCT FROM NEW.role_id
                ) THEN
                    UPDATE access.acc_active_role_sessions
                       SET invalidated_at = clock_timestamp(),
                           invalidation_reason = 'assignment_revoked',
                           session_epoch = session_epoch + 1
                     WHERE assignment_id = NEW.id
                       AND invalidated_at IS NULL;
                ELSIF TG_OP = 'DELETE' THEN
                    UPDATE access.acc_active_role_sessions
                       SET invalidated_at = clock_timestamp(),
                           invalidation_reason = 'assignment_revoked',
                           session_epoch = session_epoch + 1
                     WHERE assignment_id = OLD.id
                       AND invalidated_at IS NULL;
                END IF;

                RETURN NULL;
            END;
            $$;

            -- 9.6 L2-03 / L2-04 / L2-05: ONE canonical 9-argument Transaction Context Initializer
            --     Called by AzGuard's P0.3 TransactionContextInitializer inside AzGuard's own
            --     StorageReadSession AND write root BEFORE lockPanel(), as well as TenantSqlTransaction.
            --     Compares public.tenant_binding.resource_ref directly against opaque p_resource_ref
            --     (minted by Tenant PendingPool.php:90 as `pg:<uuid>` and stamped verbatim by MarkerWriter.php:42),
            --     binds flexcrm.actor_id first (L2-12), resolves visible companies, verifies active role binding,
            --     and sets ALL 7 flexcrm.* GUCs (including flexcrm.active_role_slug)!
            CREATE OR REPLACE FUNCTION access.init_tenant_tx_ctx_v1(
                p_account_id uuid,
                p_company_id uuid,
                p_company_mode text,
                p_actor_id uuid,
                p_active_role_id uuid,
                p_active_role_slug text,
                p_resource_ref text,
                p_incarnation uuid,
                p_recovery_generation text
            ) RETURNS TABLE(visible_company_ids uuid[], hierarchy_epoch bigint)
            LANGUAGE plpgsql
            VOLATILE
            SECURITY DEFINER
            SET search_path = pg_catalog, access, org, public, pg_temp
            AS $$
            DECLARE
                v_vis_cids        uuid[];
                v_hierarchy_epoch bigint;
            BEGIN
                IF p_account_id IS NULL
                   OR p_company_id IS NULL
                   OR p_actor_id IS NULL
                   OR p_company_mode IS NULL
                   OR p_company_mode NOT IN ('scoped', 'holding_subtree', 'holding_all')
                   OR p_resource_ref IS NULL
                   OR btrim(p_resource_ref) = ''
                   OR p_incarnation IS NULL
                   OR p_recovery_generation IS NULL
                   OR btrim(p_recovery_generation) = ''
                THEN
                    RAISE EXCEPTION 'tenant_tx_ctx_invalid: account, company, valid mode, actor, and binding claims are required'
                        USING ERRCODE = '42501';
                END IF;

                -- L2-03: Compare public.tenant_binding.resource_ref directly against opaque p_resource_ref
                --        (NEVER synthesize prefix+account_id!) along with incarnation & recovery_generation.
                IF NOT EXISTS (
                    SELECT 1
                      FROM public.tenant_binding b
                     WHERE b.singleton = true
                       AND b.protocol = 'tenant.binding/1'
                       AND b.owner_id = 'tenant-postgres'
                       AND b.resource_ref = p_resource_ref
                       AND b.incarnation = p_incarnation::text
                       AND b.recovery_generation = p_recovery_generation
                ) THEN
                    RAISE EXCEPTION 'tenant_binding_mismatch: marker check failed for resource_ref % / incarnation %',
                        p_resource_ref, p_incarnation
                        USING ERRCODE = '42501';
                END IF;

                -- L2-12: Establish flexcrm.actor_id FIRST before invoking org.resolve_visible_companies()
                PERFORM pg_catalog.set_config('flexcrm.actor_id', p_actor_id::text, true);

                v_vis_cids := org.resolve_visible_companies(p_actor_id, p_company_id, p_company_mode);
                IF cardinality(v_vis_cids) = 0 OR NOT (p_company_id = ANY(v_vis_cids)) THEN
                    RAISE EXCEPTION 'authz_membership_denied: actor % lacks access to company % in mode %',
                        p_actor_id, p_company_id, p_company_mode
                        USING ERRCODE = '42501';
                END IF;

                -- Verify active role binding whenever active_role_id is provided (prevents active_role_slug spoofing)
                IF p_active_role_id IS NOT NULL THEN
                    IF p_active_role_slug IS NULL OR btrim(p_active_role_slug) = '' THEN
                        RAISE EXCEPTION 'authz_role_slug_required: active_role_slug must be non-empty when active_role_id is set'
                            USING ERRCODE = '42501';
                    END IF;

                    IF NOT EXISTS (
                        SELECT 1
                          FROM access.acc_roles r
                         WHERE r.id = p_active_role_id
                           AND r.code = p_active_role_slug
                           AND r.deleted_at IS NULL
                           AND NOT r.is_archived
                           AND (r.company_id IS NULL OR r.company_id = p_company_id)
                    ) THEN
                        RAISE EXCEPTION 'authz_role_binding_mismatch: role % does not match slug % in company %',
                            p_active_role_id, p_active_role_slug, p_company_id
                            USING ERRCODE = '42501';
                    END IF;
                ELSIF NULLIF(btrim(COALESCE(p_active_role_slug, '')), '') IS NOT NULL THEN
                    RAISE EXCEPTION 'authz_role_id_required: active_role_slug cannot be supplied without active_role_id'
                        USING ERRCODE = '42501';
                END IF;

                -- Set ALL 7 transaction-local flexcrm.* GUCs
                PERFORM pg_catalog.set_config('flexcrm.account_id',          p_account_id::text,                  true);
                PERFORM pg_catalog.set_config('flexcrm.company_id',          p_company_id::text,                  true);
                PERFORM pg_catalog.set_config('flexcrm.company_mode',        p_company_mode,                      true);
                PERFORM pg_catalog.set_config('flexcrm.visible_company_ids', v_vis_cids::text,                    true);
                PERFORM pg_catalog.set_config('flexcrm.actor_id',            p_actor_id::text,                    true);
                PERFORM pg_catalog.set_config('flexcrm.active_role_id',      COALESCE(p_active_role_id::text, ''), true);
                PERFORM pg_catalog.set_config('flexcrm.active_role_slug',    COALESCE(p_active_role_slug, ''),     true);

                SELECT m.hierarchy_epoch INTO v_hierarchy_epoch
                  FROM org.org_tree_meta m
                 WHERE m.id = 1;

                RETURN QUERY SELECT v_vis_cids, COALESCE(v_hierarchy_epoch, 1::bigint);
            END;
            $$;

            -- 9.7 L2-10: Hardened 8-argument cross-cell Tx1 epoch fence revalidation
            --     Checks:
            --       (a) active non-revoked session in acc_active_role_sessions (for 'user')
            --           OR active assignment in acc_user_role_assignments (for non-user principals 'service'/'ai_agent'/etc.),
            --       (b) active role & active role_revision (+ active_role_slug match),
            --       (c) acc_epoch_fence + policy_epoch + AzGuard authority revision (azg_panel_state / azg_subject_revisions),
            --       (d) authoritative org.org_tree_meta.hierarchy_epoch,
            --     raising SQLSTATE P0001 on ANY mismatch!
            CREATE OR REPLACE FUNCTION access.verify_epoch_fence_v1(
                p_principal_type text,
                p_principal_id uuid,
                p_session_key text,
                p_channel text,
                p_expected_role_id uuid,
                p_expected_policy_epoch bigint,
                p_expected_access_epoch bigint,
                p_expected_org_epoch bigint
            ) RETURNS boolean
            LANGUAGE plpgsql
            VOLATILE
            SECURITY DEFINER
            SET search_path = pg_catalog, access, org, pg_temp
            AS $$
            DECLARE
                v_ctx_account       uuid;
                v_ctx_company       uuid;
                v_ctx_actor         uuid;
                v_ctx_role_id       uuid;
                v_ctx_role_slug     text;
                v_session_role_rev  bigint;
                v_role              access.acc_roles%ROWTYPE;
                v_fence             access.acc_epoch_fence%ROWTYPE;
                v_cur_policy_epoch  bigint;
                v_cur_hierarchy     bigint;
                v_azg_panel_ver     bigint;
                v_azg_subj_rev      bigint;
            BEGIN
                v_ctx_account   := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
                v_ctx_company   := NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid;
                v_ctx_actor     := NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid;
                v_ctx_role_id   := NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid;
                v_ctx_role_slug := NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '');

                IF v_ctx_account IS NULL
                   OR v_ctx_company IS NULL
                   OR v_ctx_actor IS NULL
                   OR v_ctx_role_id IS NULL
                   OR v_ctx_role_slug IS NULL
                   OR p_principal_type IS NULL
                   OR p_principal_type NOT IN ('user', 'api_key', 'agent', 'service', 'ai_agent')
                   OR p_principal_id IS NULL
                   OR p_principal_id IS DISTINCT FROM v_ctx_actor
                   OR p_expected_role_id IS NULL
                   OR p_expected_role_id IS DISTINCT FROM v_ctx_role_id
                   OR p_expected_policy_epoch IS NULL
                   OR p_expected_access_epoch IS NULL
                   OR p_expected_org_epoch IS NULL
                THEN
                    RAISE EXCEPTION 'authorization_stale_revoked: invalid or mismatched transaction fence context'
                        USING ERRCODE = 'P0001';
                END IF;

                -- (a) Active non-revoked session (for 'user') OR active assignment (for non-user principals)
                IF p_principal_type = 'user' THEN
                    IF NULLIF(btrim(COALESCE(p_session_key, '')), '') IS NULL
                       OR NULLIF(btrim(COALESCE(p_channel, '')), '') IS NULL
                    THEN
                        RAISE EXCEPTION 'authorization_stale_revoked: user session_key and channel are required'
                            USING ERRCODE = 'P0001';
                    END IF;

                    SELECT s.bound_role_revision
                      INTO v_session_role_rev
                      FROM access.acc_active_role_sessions s
                      JOIN access.acc_user_role_assignments a
                        ON a.id = s.assignment_id
                       AND a.company_id = s.company_id
                     WHERE s.session_key = p_session_key
                       AND s.channel = p_channel
                       AND s.company_id = v_ctx_company
                       AND s.principal_type = 'user'
                       AND s.principal_id = p_principal_id
                       AND s.active_role_id = p_expected_role_id
                       AND s.invalidated_at IS NULL
                       AND (s.expires_at IS NULL OR s.expires_at > clock_timestamp())
                       AND a.revoked_at IS NULL
                       AND (a.expires_at IS NULL OR a.expires_at > clock_timestamp())
                       FOR SHARE OF s, a;

                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'authorization_stale_revoked: active user role session missing, expired, or revoked'
                            USING ERRCODE = 'P0001';
                    END IF;
                ELSE
                    PERFORM 1
                      FROM access.acc_user_role_assignments a
                     WHERE a.company_id = v_ctx_company
                       AND a.principal_type = p_principal_type
                       AND a.principal_id = p_principal_id
                       AND a.role_id = p_expected_role_id
                       AND a.revoked_at IS NULL
                       AND (a.expires_at IS NULL OR a.expires_at > clock_timestamp())
                       FOR SHARE;

                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'authorization_stale_revoked: active non-user role assignment missing, expired, or revoked'
                            USING ERRCODE = 'P0001';
                    END IF;
                END IF;

                -- (b) Active role validity, company scope, slug binding, and active role_revision
                SELECT * INTO v_role
                  FROM access.acc_roles r
                 WHERE r.id = p_expected_role_id
                   FOR SHARE;

                IF NOT FOUND
                   OR v_role.deleted_at IS NOT NULL
                   OR v_role.is_archived
                   OR (v_role.company_id IS NOT NULL AND v_role.company_id IS DISTINCT FROM v_ctx_company)
                   OR v_role.code IS DISTINCT FROM v_ctx_role_slug
                THEN
                    RAISE EXCEPTION 'authorization_stale_revoked: active role % invalid, archived, or slug mismatched',
                        p_expected_role_id
                        USING ERRCODE = 'P0001';
                END IF;

                IF p_principal_type = 'user' AND v_session_role_rev IS DISTINCT FROM v_role.role_revision THEN
                    RAISE EXCEPTION 'authorization_stale_revoked: session role_revision % drifted from current %',
                        v_session_role_rev, v_role.role_revision
                        USING ERRCODE = 'P0001';
                END IF;

                -- (c) Policy epoch + acc_epoch_fence + AzGuard authority revision
                SELECT c.policy_epoch INTO v_cur_policy_epoch
                  FROM org.org_entitlement_cache c
                 WHERE c.id = 1
                   FOR SHARE;

                IF NOT FOUND OR v_cur_policy_epoch IS DISTINCT FROM p_expected_policy_epoch THEN
                    RAISE EXCEPTION 'authorization_stale_revoked: policy_epoch mismatch (% <> %)',
                        v_cur_policy_epoch, p_expected_policy_epoch
                        USING ERRCODE = 'P0001';
                END IF;

                SELECT * INTO v_fence
                  FROM access.acc_epoch_fence f
                 WHERE f.company_id = v_ctx_company
                   AND f.principal_type = p_principal_type
                   AND f.principal_id = p_principal_id
                   FOR SHARE;

                IF NOT FOUND
                   OR v_fence.access_epoch IS DISTINCT FROM p_expected_access_epoch
                   OR v_fence.org_scope_epoch IS DISTINCT FROM p_expected_org_epoch
                   OR v_fence.role_revision IS DISTINCT FROM v_role.role_revision
                THEN
                    RAISE EXCEPTION 'authorization_stale_revoked: acc_epoch_fence drift for principal %',
                        p_principal_id
                        USING ERRCODE = 'P0001';
                END IF;

                IF to_regclass('access.azg_panel_state') IS NOT NULL
                   AND to_regclass('access.azg_subject_revisions') IS NOT NULL
                THEN
                    EXECUTE $q$
                        SELECT ps.version, COALESCE(sr.revision, 0)
                          FROM access.azg_panel_state ps
                          LEFT JOIN access.azg_subject_revisions sr
                            ON sr.panel = ps.panel
                           AND sr.subject_id = $2
                         WHERE ps.panel = $1
                           FOR SHARE OF ps
                    $q$ INTO v_azg_panel_ver, v_azg_subj_rev USING v_role.azguard_panel, p_principal_id::text;

                    IF COALESCE(v_azg_panel_ver, 0) IS DISTINCT FROM v_fence.azg_panel_version
                       OR COALESCE(v_azg_subj_rev, 0) IS DISTINCT FROM v_fence.azg_subject_revision
                    THEN
                        RAISE EXCEPTION 'authorization_stale_revoked: AzGuard authority revision drift (panel %/% subject %/%)',
                            v_azg_panel_ver, v_fence.azg_panel_version, v_azg_subj_rev, v_fence.azg_subject_revision
                            USING ERRCODE = 'P0001';
                    END IF;
                END IF;

                -- (d) Authoritative org.org_tree_meta.hierarchy_epoch check
                SELECT m.hierarchy_epoch INTO v_cur_hierarchy
                  FROM org.org_tree_meta m
                 WHERE m.id = 1
                   FOR SHARE;

                IF NOT FOUND OR v_cur_hierarchy IS DISTINCT FROM p_expected_org_epoch THEN
                    RAISE EXCEPTION 'authorization_stale_revoked: org_tree_meta.hierarchy_epoch drift (% <> %)',
                        v_cur_hierarchy, p_expected_org_epoch
                        USING ERRCODE = 'P0001';
                END IF;

                RETURN true;
            END;
            $$;

            -- 9.8 L2-10 / L2-27 / R2-46: Narrow cross-cell atomic company-scoped Class C entity quota consumer
            --     * Strictly numeric(38,0) (matches 38-digit Tariffler finite limits; NULL = unlimited)
            --     * Validates (p_operation_key, p_metric_key) against internal server-side allowlist + delta direction
            --     * Clamps effective limit to signed org.org_entitlement_cache cap if present
            --     * Contention => 55P03 (HTTP 409 command_in_progress); Exceeded => P0001 (HTTP 402 quota_exceeded)
            CREATE OR REPLACE FUNCTION access.consume_entity_quota_v1(
                p_operation_key text,
                p_metric_key text,
                p_delta numeric(38,0),
                p_limit numeric(38,0)
            ) RETURNS numeric(38,0)
            LANGUAGE plpgsql
            VOLATILE
            SECURITY DEFINER
            SET search_path = pg_catalog, access, org, pg_temp
            AS $$
            DECLARE
                v_ctx_account     uuid;
                v_ctx_company     uuid;
                v_vis_cids        uuid[];
                v_direction       text;
                v_snapshot_limit  numeric(38,0);
                v_effective_limit numeric(38,0);
                v_current         numeric(38,0);
                v_next            numeric(38,0);
            BEGIN
                v_ctx_account := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
                v_ctx_company := NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid;
                v_vis_cids    := COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]);

                IF v_ctx_account IS NULL
                   OR v_ctx_company IS NULL
                   OR v_ctx_company = '00000000-0000-0000-0000-000000000000'::uuid
                   OR NOT (v_ctx_company = ANY(v_vis_cids))
                THEN
                    RAISE EXCEPTION 'quota_company_scope_denied' USING ERRCODE = '42501';
                END IF;

                IF p_delta IS NULL OR p_delta = 0 OR p_delta <> trunc(p_delta) THEN
                    RAISE EXCEPTION 'quota_invalid_delta' USING ERRCODE = '22023';
                END IF;

                IF p_limit IS NOT NULL AND (p_limit < 0 OR p_limit <> trunc(p_limit)) THEN
                    RAISE EXCEPTION 'quota_invalid_limit' USING ERRCODE = '22023';
                END IF;

                -- Internal server-side (operation_key, metric_key) allowlist preventing arbitrary metric/limit spoofing
                v_direction := CASE
                    WHEN (p_operation_key, p_metric_key) IN (
                        ('crm.deal.create',       'crm.deals.active'),
                        ('crm.contact.create',    'crm.contacts.active'),
                        ('crm.company.create',    'crm.companies.active'),
                        ('crm.pipeline.create',   'crm.pipelines.active'),
                        ('org.department.create', 'org.departments.active'),
                        ('tasks.template.create', 'tasks.templates.active'),
                        ('tasks.process.create',  'tasks.processes.active'),
                        ('soc.group.create',      'soc.groups.active'),
                        ('files.template.create', 'files.templates.active'),
                        ('comms.webhook.create',  'comms.webhooks.active'),
                        ('ai.agent.create',       'ai.agents.active'),
                        ('cns.object.create',     'cns.objects.active')
                    ) THEN 'inc'
                    WHEN (p_operation_key, p_metric_key) IN (
                        ('crm.deal.archive',       'crm.deals.active'),
                        ('crm.contact.archive',    'crm.contacts.active'),
                        ('crm.company.archive',    'crm.companies.active'),
                        ('crm.pipeline.archive',   'crm.pipelines.active'),
                        ('org.department.delete',  'org.departments.active'),
                        ('tasks.template.archive', 'tasks.templates.active'),
                        ('tasks.process.archive',  'tasks.processes.active'),
                        ('soc.group.archive',      'soc.groups.active'),
                        ('files.template.archive', 'files.templates.active'),
                        ('comms.webhook.delete',   'comms.webhooks.active'),
                        ('ai.agent.archive',       'ai.agents.active'),
                        ('cns.object.archive',     'cns.objects.active')
                    ) THEN 'dec'
                    WHEN p_operation_key = 'quota.reconcile.company'
                         AND p_metric_key IN (
                             'crm.deals.active', 'crm.contacts.active', 'crm.companies.active',
                             'crm.pipelines.active', 'org.departments.active', 'tasks.templates.active',
                             'tasks.processes.active', 'soc.groups.active', 'files.templates.active',
                             'comms.webhooks.active', 'ai.agents.active', 'cns.objects.active'
                         )
                         AND (
                             pg_catalog.pg_has_role(session_user, 'crm_core_worker', 'MEMBER')
                             OR pg_catalog.pg_has_role(session_user, 'crm_core_maintenance', 'MEMBER')
                         )
                    THEN 'reconcile'
                    ELSE NULL
                END;

                IF v_direction IS NULL THEN
                    RAISE EXCEPTION 'quota_operation_metric_denied: unauthorized pair (%, %)',
                        COALESCE(p_operation_key, '<null>'), COALESCE(p_metric_key, '<null>')
                        USING ERRCODE = '42501';
                END IF;

                IF (v_direction = 'inc' AND p_delta < 0) OR (v_direction = 'dec' AND p_delta > 0) THEN
                    RAISE EXCEPTION 'quota_delta_direction_mismatch: operation % does not permit delta %',
                        p_operation_key, p_delta
                        USING ERRCODE = '42501';
                END IF;

                -- Clamp against signed org.org_entitlement_cache finite cap if present (prevents caller limit spoofing)
                SELECT NULLIF(c.payload_json -> 'limits' ->> p_metric_key, '')::numeric(38,0)
                  INTO v_snapshot_limit
                  FROM org.org_entitlement_cache c
                 WHERE c.id = 1;

                IF v_snapshot_limit IS NOT NULL THEN
                    v_effective_limit := CASE
                        WHEN p_limit IS NULL OR p_limit > v_snapshot_limit THEN v_snapshot_limit
                        ELSE p_limit
                    END;
                ELSE
                    v_effective_limit := p_limit;
                END IF;

                IF NOT pg_catalog.pg_try_advisory_xact_lock(
                    pg_catalog.hashtextextended('quota:co:' || v_ctx_company::text || ':' || p_metric_key, 0)
                ) THEN
                    RAISE EXCEPTION 'command_in_progress: concurrent quota mutation for %', p_metric_key
                        USING ERRCODE = '55P03';
                END IF;

                INSERT INTO access.acc_quota_counters (company_id, metric_key, current_count, updated_at)
                VALUES (v_ctx_company, p_metric_key, 0, clock_timestamp())
                ON CONFLICT (company_id, metric_key) DO SELECT FOR UPDATE
                RETURNING current_count INTO v_current;

                v_next := v_current + p_delta;
                IF v_next < 0 THEN
                    RAISE EXCEPTION 'quota_counter_underflow: % would become %', p_metric_key, v_next
                        USING ERRCODE = '22023';
                END IF;

                IF p_delta > 0 AND v_direction <> 'reconcile' AND v_effective_limit IS NOT NULL AND v_next > v_effective_limit THEN
                    RAISE EXCEPTION 'quota_exceeded: % (% > %)', p_metric_key, v_next, v_effective_limit
                        USING ERRCODE = 'P0001';
                END IF;

                UPDATE access.acc_quota_counters
                   SET current_count = v_next,
                       updated_at = clock_timestamp()
                 WHERE company_id = v_ctx_company
                   AND metric_key = p_metric_key;

                RETURN v_next;
            END;
            $$;

            -- 9.9 L2-27 / R2-46: Narrow cross-cell atomic account-wide Class C quota consumer
            --     * Strictly numeric(38,0) (NULL = unlimited)
            --     * Validates (p_operation_key, p_metric_key) against internal server-side allowlist
            --     * Enforces flexcrm.company_mode = 'holding_all' OR authorized worker role (crm_core_worker / cell worker)
            CREATE OR REPLACE FUNCTION access.consume_account_quota_v1(
                p_operation_key text,
                p_metric_key text,
                p_delta numeric(38,0),
                p_limit numeric(38,0)
            ) RETURNS numeric(38,0)
            LANGUAGE plpgsql
            VOLATILE
            SECURITY DEFINER
            SET search_path = pg_catalog, access, org, pg_temp
            AS $$
            DECLARE
                v_ctx_account     uuid;
                v_ctx_company     uuid;
                v_is_holding_all  boolean;
                v_is_auth_worker  boolean;
                v_direction       text;
                v_snapshot_limit  numeric(38,0);
                v_effective_limit numeric(38,0);
                v_current         numeric(38,0);
                v_next            numeric(38,0);
            BEGIN
                v_ctx_account    := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
                v_ctx_company    := NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid;
                v_is_holding_all := (pg_catalog.current_setting('flexcrm.company_mode', true) = 'holding_all');
                v_is_auth_worker := pg_catalog.pg_has_role(session_user, 'crm_core_worker', 'MEMBER')
                    OR pg_catalog.pg_has_role(session_user, 'crm_core_maintenance', 'MEMBER')
                    OR (p_metric_key = 'files.storage.bytes' AND pg_catalog.pg_has_role(session_user, 'office_files_worker', 'MEMBER'))
                    OR (p_metric_key = 'ai.credits.monthly' AND pg_catalog.pg_has_role(session_user, 'ai_gateway_worker', 'MEMBER'));

                IF v_ctx_account IS NULL OR v_ctx_company IS NULL THEN
                    RAISE EXCEPTION 'quota_account_scope_denied' USING ERRCODE = '42501';
                END IF;

                -- L2-27: Account-wide quota mutations strictly require holding_all mode OR authorized worker role
                IF NOT (v_is_holding_all OR v_is_auth_worker) THEN
                    RAISE EXCEPTION 'quota_account_privilege_denied: requires holding_all mode or authorized worker role'
                        USING ERRCODE = '42501';
                END IF;

                IF p_delta IS NULL OR p_delta = 0 OR p_delta <> trunc(p_delta) THEN
                    RAISE EXCEPTION 'quota_invalid_delta' USING ERRCODE = '22023';
                END IF;

                IF p_limit IS NOT NULL AND (p_limit < 0 OR p_limit <> trunc(p_limit)) THEN
                    RAISE EXCEPTION 'quota_invalid_limit' USING ERRCODE = '22023';
                END IF;

                -- Internal server-side (operation_key, metric_key) allowlist for account-wide counters
                v_direction := CASE
                    WHEN (p_operation_key, p_metric_key) IN (
                        ('org.company.create',     'org.companies.active'),
                        ('org.seat.activate',      'org.seats.active'),
                        ('org.invitation.create',  'org.seats.active'),
                        ('files.storage.allocate', 'files.storage.bytes'),
                        ('ai.credits.reserve',     'ai.credits.monthly')
                    ) THEN 'inc'
                    WHEN (p_operation_key, p_metric_key) IN (
                        ('org.company.archive',   'org.companies.active'),
                        ('org.seat.deactivate',   'org.seats.active'),
                        ('org.invitation.revoke', 'org.seats.active'),
                        ('files.storage.release', 'files.storage.bytes'),
                        ('ai.credits.release',    'ai.credits.monthly')
                    ) THEN 'dec'
                    WHEN p_operation_key = 'quota.reconcile.account'
                         AND p_metric_key IN ('org.companies.active', 'org.seats.active', 'files.storage.bytes', 'ai.credits.monthly')
                         AND (
                             pg_catalog.pg_has_role(session_user, 'crm_core_worker', 'MEMBER')
                             OR pg_catalog.pg_has_role(session_user, 'crm_core_maintenance', 'MEMBER')
                         )
                    THEN 'reconcile'
                    ELSE NULL
                END;

                IF v_direction IS NULL THEN
                    RAISE EXCEPTION 'quota_account_operation_metric_denied: unauthorized pair (%, %)',
                        COALESCE(p_operation_key, '<null>'), COALESCE(p_metric_key, '<null>')
                        USING ERRCODE = '42501';
                END IF;

                IF (v_direction = 'inc' AND p_delta < 0) OR (v_direction = 'dec' AND p_delta > 0) THEN
                    RAISE EXCEPTION 'quota_delta_direction_mismatch: operation % does not permit delta %',
                        p_operation_key, p_delta
                        USING ERRCODE = '42501';
                END IF;

                SELECT NULLIF(c.payload_json -> 'limits' ->> p_metric_key, '')::numeric(38,0)
                  INTO v_snapshot_limit
                  FROM org.org_entitlement_cache c
                 WHERE c.id = 1;

                IF v_snapshot_limit IS NOT NULL THEN
                    v_effective_limit := CASE
                        WHEN p_limit IS NULL OR p_limit > v_snapshot_limit THEN v_snapshot_limit
                        ELSE p_limit
                    END;
                ELSE
                    v_effective_limit := p_limit;
                END IF;

                IF NOT pg_catalog.pg_try_advisory_xact_lock(
                    pg_catalog.hashtextextended('quota:acc:' || p_metric_key, 0)
                ) THEN
                    RAISE EXCEPTION 'command_in_progress: concurrent account quota mutation for %', p_metric_key
                        USING ERRCODE = '55P03';
                END IF;

                INSERT INTO access.acc_account_quota_counters (metric_key, current_count, updated_at)
                VALUES (p_metric_key, 0, clock_timestamp())
                ON CONFLICT (metric_key) DO SELECT FOR UPDATE
                RETURNING current_count INTO v_current;

                v_next := v_current + p_delta;
                IF v_next < 0 THEN
                    RAISE EXCEPTION 'quota_counter_underflow: % would become %', p_metric_key, v_next
                        USING ERRCODE = '22023';
                END IF;

                IF p_delta > 0 AND v_direction <> 'reconcile' AND v_effective_limit IS NOT NULL AND v_next > v_effective_limit THEN
                    RAISE EXCEPTION 'quota_exceeded: % (% > %)', p_metric_key, v_next, v_effective_limit
                        USING ERRCODE = 'P0001';
                END IF;

                UPDATE access.acc_account_quota_counters
                   SET current_count = v_next,
                       updated_at = clock_timestamp()
                 WHERE metric_key = p_metric_key;

                RETURN v_next;
            END;
            $$;

            REVOKE ALL ON FUNCTION access.trg_acc_roles_invalidate_sessions() FROM PUBLIC;
            REVOKE ALL ON FUNCTION access.trg_acc_roles_check_company_change() FROM PUBLIC;
            REVOKE ALL ON FUNCTION access.trg_acc_ura_check_role_company() FROM PUBLIC;
            REVOKE ALL ON FUNCTION access.trg_acc_role_permissions_guard() FROM PUBLIC;
            REVOKE ALL ON FUNCTION access.trg_acc_ura_prevent_last_owner() FROM PUBLIC;
            REVOKE ALL ON FUNCTION access.trg_acc_ura_change() FROM PUBLIC;
            REVOKE ALL ON FUNCTION access.init_tenant_tx_ctx_v1(uuid, uuid, text, uuid, uuid, text, text, uuid, text) FROM PUBLIC;
            REVOKE ALL ON FUNCTION access.verify_epoch_fence_v1(text, uuid, text, text, uuid, bigint, bigint, bigint) FROM PUBLIC;
            REVOKE ALL ON FUNCTION access.consume_entity_quota_v1(text, text, numeric, numeric) FROM PUBLIC;
            REVOKE ALL ON FUNCTION access.consume_account_quota_v1(text, text, numeric, numeric) FROM PUBLIC;

            -- L2-02: Grant EXECUTE on definer trigger functions to table owner/migrator BEFORE CREATE TRIGGER
            GRANT EXECUTE ON FUNCTION access.trg_acc_roles_invalidate_sessions() TO crm_core_owner, crm_core_migrator;
            GRANT EXECUTE ON FUNCTION access.trg_acc_roles_check_company_change() TO crm_core_owner, crm_core_migrator;
            GRANT EXECUTE ON FUNCTION access.trg_acc_ura_check_role_company() TO crm_core_owner, crm_core_migrator;
            GRANT EXECUTE ON FUNCTION access.trg_acc_role_permissions_guard() TO crm_core_owner, crm_core_migrator;
            GRANT EXECUTE ON FUNCTION access.trg_acc_ura_prevent_last_owner() TO crm_core_owner, crm_core_migrator;
            GRANT EXECUTE ON FUNCTION access.trg_acc_ura_change() TO crm_core_owner, crm_core_migrator;

            -- L2-04 / L2-10 / L2-27: Grant EXECUTE on narrow helpers to all 4 tenant cell roles (0 raw table DML!)
            GRANT EXECUTE ON FUNCTION access.init_tenant_tx_ctx_v1(uuid, uuid, text, uuid, uuid, text, text, uuid, text)
                TO crm_core_runtime, crm_core_worker,
                   office_files_runtime, office_files_worker,
                   comms_social_runtime, comms_social_worker,
                   ai_gateway_runtime, ai_gateway_worker;
            GRANT EXECUTE ON FUNCTION access.verify_epoch_fence_v1(text, uuid, text, text, uuid, bigint, bigint, bigint)
                TO crm_core_runtime, crm_core_worker,
                   office_files_runtime, office_files_worker,
                   comms_social_runtime, comms_social_worker,
                   ai_gateway_runtime, ai_gateway_worker;
            GRANT EXECUTE ON FUNCTION access.consume_entity_quota_v1(text, text, numeric, numeric)
                TO crm_core_runtime, crm_core_worker,
                   office_files_runtime, office_files_worker,
                   comms_social_runtime, comms_social_worker,
                   ai_gateway_runtime, ai_gateway_worker;
            GRANT EXECUTE ON FUNCTION access.consume_account_quota_v1(text, text, numeric, numeric)
                TO crm_core_runtime, crm_core_worker,
                   office_files_runtime, office_files_worker,
                   comms_social_runtime, comms_social_worker,
                   ai_gateway_runtime, ai_gateway_worker;

            RESET ROLE;
            REVOKE CREATE ON SCHEMA access FROM org_tree_reader;
        SQL);

        $db->unprepared(<<<'SQL'
            -- Cell migrator creates triggers strictly as crm_core_owner AFTER privileged DBA bootstrap granted EXECUTE
            SET LOCAL ROLE crm_core_owner;

            CREATE TRIGGER acc_roles_check_company_change_trg
                BEFORE UPDATE OF company_id ON access.acc_roles
                FOR EACH ROW
                EXECUTE FUNCTION access.trg_acc_roles_check_company_change();

            CREATE TRIGGER acc_roles_invalidate_sessions_trg
                AFTER UPDATE OF is_archived, deleted_at ON access.acc_roles
                FOR EACH ROW
                EXECUTE FUNCTION access.trg_acc_roles_invalidate_sessions();

            CREATE TRIGGER acc_role_permissions_guard_trg
                BEFORE INSERT OR UPDATE OR DELETE ON access.acc_role_permissions
                FOR EACH ROW
                EXECUTE FUNCTION access.trg_acc_role_permissions_guard();

            CREATE TRIGGER acc_ura_check_role_company_trg
                BEFORE INSERT OR UPDATE OF role_id, company_id ON access.acc_user_role_assignments
                FOR EACH ROW
                EXECUTE FUNCTION access.trg_acc_ura_check_role_company();

            CREATE CONSTRAINT TRIGGER acc_ura_prevent_last_owner_trg
                AFTER INSERT OR UPDATE OF revoked_at, role_id, expires_at, company_id, principal_type, principal_id OR DELETE
                ON access.acc_user_role_assignments
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW
                EXECUTE FUNCTION access.trg_acc_ura_prevent_last_owner();

            CREATE TRIGGER acc_ura_change_trg
                AFTER INSERT OR UPDATE OR DELETE ON access.acc_user_role_assignments
                FOR EACH ROW
                EXECUTE FUNCTION access.trg_acc_ura_change();

            RESET ROLE;
        SQL);

        // =====================================================================
        // 10. ENABLE + FORCE RLS Policies (L2-01 Outer ::uuid[] Cast, L2-06
        //     Command-Specific 4-Policy Template A & Split Template B)
        // =====================================================================
        $db->unprepared(<<<'SQL'
            -- 10.1 Split Template B on nullable-company_id tables (acc_roles, acc_role_permissions)
            DO $$
            DECLARE
                v_tbl text;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY['acc_roles', 'acc_role_permissions'] LOOP
                    EXECUTE format('ALTER TABLE access.%I ENABLE ROW LEVEL SECURITY', v_tbl);
                    EXECUTE format('ALTER TABLE access.%I FORCE  ROW LEVEL SECURITY', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON access.%I
                            AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                            USING (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    company_id IS NULL
                                    OR company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                                )
                            )
                    $p$, 'p_' || v_tbl || '_select', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON access.%I
                            AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                            WITH CHECK (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                    OR (company_id IS NULL
                                        AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                                )
                            )
                    $p$, 'p_' || v_tbl || '_insert', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON access.%I
                            AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                            USING (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                    OR (company_id IS NULL
                                        AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                                )
                            )
                            WITH CHECK (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                    OR (company_id IS NULL
                                        AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                                )
                            )
                    $p$, 'p_' || v_tbl || '_update', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON access.%I
                            AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                            USING (
                                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                                AND (
                                    (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
                                    OR (company_id IS NULL
                                        AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
                                )
                            )
                    $p$, 'p_' || v_tbl || '_delete', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON access.%I
                            AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_tbl);
                END LOOP;
            END;
            $$;

            -- 10.2 Command-Specific 4-Policy Template A (L2-01 & L2-06) on company-owned tables
            DO $$
            DECLARE
                v_tbl text;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY[
                    'acc_user_role_assignments',
                    'acc_active_role_sessions',
                    'acc_resource_acls',
                    'acc_node_ancestors',
                    'acc_epoch_fence',
                    'acc_quota_counters'
                ] LOOP
                    EXECUTE format('ALTER TABLE access.%I ENABLE ROW LEVEL SECURITY', v_tbl);
                    EXECUTE format('ALTER TABLE access.%I FORCE  ROW LEVEL SECURITY', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON access.%I
                            AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                            USING (
                                company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_select', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON access.%I
                            AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                            WITH CHECK (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_insert', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON access.%I
                            AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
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
                        CREATE POLICY %I ON access.%I
                            AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                            USING (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_delete', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON access.%I
                            AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_tbl);
                END LOOP;
            END;
            $$;

            -- 10.3 access.acc_account_quota_counters (L2-27: account-wide SELECT-only; mutated via consume_account_quota_v1)
            ALTER TABLE access.acc_account_quota_counters ENABLE ROW LEVEL SECURITY;
            ALTER TABLE access.acc_account_quota_counters FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_acc_account_quota_counters_select ON access.acc_account_quota_counters
                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL);

            CREATE POLICY p_acc_account_quota_counters_system ON access.acc_account_quota_counters
                AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- Least-privilege DML grants (ZERO raw table DML to other cells; ZERO TRUNCATE; L2-37 archiver/replicator)
            REVOKE ALL ON ALL TABLES IN SCHEMA access FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA access TO crm_core_runtime, crm_core_worker;
            REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON access.acc_account_quota_counters
                FROM crm_core_runtime, crm_core_worker;
            REVOKE TRUNCATE ON ALL TABLES IN SCHEMA access FROM crm_core_runtime, crm_core_worker;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA access TO crm_core_runtime, crm_core_worker;

            -- L2-37: Archiver & logical replicator read grants + future objects (owner AND migrator)
            GRANT SELECT ON ALL TABLES IN SCHEMA access TO flexcrm_archiver, flexcrm_replicator;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA access TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA access
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA access
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA access
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA access
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
        SQL);
    }

    public function down(): void
    {
        $conn = $this->getConnection() ?? (string) config('database.default');
        $this->assertDisposableDownAllowed($conn);

        $db = DB::connection($conn);
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS access.consume_account_quota_v1(text, text, numeric, numeric);
            DROP FUNCTION IF EXISTS access.consume_entity_quota_v1(text, text, numeric, numeric);
            DROP FUNCTION IF EXISTS access.verify_epoch_fence_v1(text, uuid, text, text, uuid, bigint, bigint, bigint);
            DROP FUNCTION IF EXISTS access.init_tenant_tx_ctx_v1(uuid, uuid, text, uuid, uuid, text, text, uuid, text);

            DROP TABLE IF EXISTS access.acc_account_quota_counters;
            DROP TABLE IF EXISTS access.acc_quota_counters;
            DROP TABLE IF EXISTS access.acc_epoch_fence;
            DROP TABLE IF EXISTS access.acc_node_ancestors;
            DROP TABLE IF EXISTS access.acc_resource_acls;
            DROP TABLE IF EXISTS access.acc_active_role_sessions;
            DROP TABLE IF EXISTS access.acc_user_role_assignments;
            DROP TABLE IF EXISTS access.acc_role_permissions;
            DROP TABLE IF EXISTS access.acc_roles;

            DROP FUNCTION IF EXISTS access.trg_acc_ura_change();
            DROP FUNCTION IF EXISTS access.trg_acc_ura_prevent_last_owner();
            DROP FUNCTION IF EXISTS access.trg_acc_ura_check_role_company();
            DROP FUNCTION IF EXISTS access.trg_acc_ura_immutable_identity();
            DROP FUNCTION IF EXISTS access.trg_acc_role_permissions_guard();
            DROP FUNCTION IF EXISTS access.trg_acc_roles_check_company_change();
            DROP FUNCTION IF EXISTS access.trg_acc_roles_invalidate_sessions();
            DROP FUNCTION IF EXISTS access.trg_acc_roles_protect_system();
            DROP FUNCTION IF EXISTS access.scope_rank(varchar);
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
