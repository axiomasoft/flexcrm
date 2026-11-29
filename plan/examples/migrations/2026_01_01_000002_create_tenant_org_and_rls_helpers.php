<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reference Laravel 13.44+ Migration (Tenant DB `acc_<hex>` / Golden Template `template_flexcrm_vN`).
 *
 * Scope:
 *  - Extensions in dedicated `ext` schema (`ltree`, `btree_gist`, `pg_trgm`, `vector`; `citext` banned).
 *  - Strict `public.tenant_binding` (ONLY table in `public`, owned by `cp_owner`, seeded with exact 1
 *    trusted template marker row `owner_id = 'tenant-postgres'`, 0 functions — gate `V1`, `L2-03`).
 *  - Schema `org`: 10 `org_*` tables (incl. `org_companies` `ext.ltree` non-unique INN/KPP/OGRN,
 *    `org_departments` + trigger-maintained `org_dept_closure` with company-qualified FKs `L2-16`,
 *    N:M `org_department_members`, `org_invitations` with `ON DELETE SET NULL (department_id)` `L2-17`,
 *    `org_settings` with command-specific `account_id`-guarded RLS `L2-18`, column-level `UPDATE`
 *    on `org_users` + read-only `org_tree_meta` `L2-15`) + 3 Packman `mod_*` tables (`module_name`).
 *  - `SECURITY DEFINER` `org.resolve_visible_companies(uuid, uuid, text)` (rejecting NULL/empty or
 *    mismatched `flexcrm.actor_id` unconditionally — `L2-12`) + statement-level `AFTER INSERT`
 *    transition-table closure maintenance (`REFERENCING NEW TABLE AS new_rows`, `L2-16`) installed
 *    strictly inside the privileged DBA bootstrap step (`flexcrm_bootstrap_admin`, `L2-02`,
 *    `SET search_path = pg_catalog, org, ext, pg_temp`, gate `V2`) BEFORE cell migrator creates triggers.
 *  - Command-specific 4-policy Template A (`FOR SELECT/INSERT/UPDATE/DELETE`) with outer `::uuid[]`
 *    cast (`L2-01`, `L2-06`) + `system` policy strictly to `crm_core_maintenance, crm_core_migrator`.
 *
 * @see plan/specs/ddl/00-conventions-and-rls-templates.md
 * @see plan/specs/ddl/02-org-and-access.md
 * @see plan/decisions/02-tenancy-provisioning-org.md (ADR-012, ADR-014, ADR-016)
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

        // =====================================================================
        // 1. Dedicated `ext` Schema Extensions & `public` Hardening (V1, L2-02)
        // =====================================================================
        $bootstrapDb->unprepared(<<<'SQL'
            -- Privileged DBA bootstrap step (flexcrm_bootstrap_admin): install extensions in `ext` & harden `public`
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';

            REVOKE CREATE ON SCHEMA public FROM PUBLIC;

            CREATE SCHEMA IF NOT EXISTS ext;
            CREATE EXTENSION IF NOT EXISTS ltree SCHEMA ext;
            CREATE EXTENSION IF NOT EXISTS btree_gist SCHEMA ext;
            CREATE EXTENSION IF NOT EXISTS pg_trgm SCHEMA ext;
            CREATE EXTENSION IF NOT EXISTS vector SCHEMA ext;

            REVOKE ALL ON SCHEMA ext FROM PUBLIC;
            GRANT USAGE ON SCHEMA ext
                TO crm_core_owner, crm_core_migrator, crm_core_maintenance, crm_core_runtime, crm_core_worker,
                   office_files_owner, office_files_migrator, office_files_maintenance, office_files_runtime, office_files_worker,
                   comms_social_owner, comms_social_migrator, comms_social_maintenance, comms_social_runtime, comms_social_worker,
                   ai_gateway_owner, ai_gateway_migrator, ai_gateway_maintenance, ai_gateway_runtime, ai_gateway_worker,
                   org_tree_reader, flexcrm_archiver, flexcrm_replicator;

            CREATE SCHEMA IF NOT EXISTS org AUTHORIZATION crm_core_owner;
            REVOKE ALL ON SCHEMA org FROM PUBLIC;
            -- L2-12: Grant USAGE on schema `org` to all 4 tenant cell roles so they can invoke
            -- org.resolve_visible_companies(uuid, uuid, text) with ZERO raw table grants to other cells.
            GRANT USAGE ON SCHEMA org
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator,
                   office_files_runtime, office_files_worker, office_files_maintenance,
                   comms_social_runtime, comms_social_worker, comms_social_maintenance,
                   ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance,
                   org_tree_reader, flexcrm_archiver, flexcrm_replicator;
            GRANT USAGE ON SCHEMA public
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator,
                   office_files_runtime, office_files_worker, office_files_maintenance,
                   comms_social_runtime, comms_social_worker, comms_social_maintenance,
                   ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance,
                   org_tree_reader, flexcrm_archiver, flexcrm_replicator;
        SQL);

        // =====================================================================
        // 2. Strict `public.tenant_binding` (ONLY table in `public`, V1, L2-03)
        //    Owned by `cp_owner` and seeded with exact 1 trusted template marker
        // =====================================================================
        $bootstrapDb->unprepared(<<<'SQL'
            -- Privileged DBA bootstrap step (flexcrm_bootstrap_admin): create cp_owner-owned public.tenant_binding
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';

            SET LOCAL ROLE cp_owner;

            CREATE TABLE IF NOT EXISTS public.tenant_binding (
                singleton           boolean      PRIMARY KEY DEFAULT true,
                protocol            varchar(128) NOT NULL,
                owner_id            varchar(128) NOT NULL,
                resource_ref        varchar(128) NOT NULL,
                incarnation         varchar(128) NOT NULL,
                recovery_generation varchar(128) NOT NULL,
                CONSTRAINT chk_tenant_binding_singleton CHECK (singleton)
            );

            -- L2-03: Seed exact cardinality = 1 trusted template marker row required by MarkerWriter.php:38-45
            -- (On clone, MarkerWriter stamps opaque resource_ref `pg:<uuid>` minted by PendingPool.php:90)
            INSERT INTO public.tenant_binding (
                singleton,
                protocol,
                owner_id,
                resource_ref,
                incarnation,
                recovery_generation
            ) VALUES (
                true,
                'tenant.binding/1',
                'tenant-postgres',
                'template:template_flexcrm_v1',
                uuidv7()::text,
                substr(encode(pg_catalog.sha256('template:template_flexcrm_v1'::bytea), 'hex'), 1, 32)
            )
            ON CONFLICT (singleton) DO NOTHING;

            REVOKE ALL ON TABLE public.tenant_binding FROM PUBLIC;
            GRANT SELECT ON TABLE public.tenant_binding
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance,
                   office_files_runtime, office_files_worker, office_files_maintenance,
                   comms_social_runtime, comms_social_worker, comms_social_maintenance,
                   ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance,
                   org_tree_reader, flexcrm_archiver, flexcrm_replicator;

            RESET ROLE;
        SQL);

        // =====================================================================
        // 3. Schema `org`: Core Organization & Holding Tree Tables
        // =====================================================================

        // 3.1 org.org_tree_meta (singleton epoch tracker; exempt from V5 RLS)
        $schema->create('org.org_tree_meta', static function (Blueprint $table): void {
            $table->smallInteger('id')->default(1)->primary();
            $table->bigInteger('hierarchy_epoch')->default(1);
            $table->bigInteger('org_epoch')->storedAs('hierarchy_epoch');
            $table->timestampTz('updated_at')->useCurrent();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE org.org_tree_meta
                ADD CONSTRAINT chk_org_tree_meta_singleton CHECK (id = 1),
                ADD CONSTRAINT chk_org_tree_meta_epoch CHECK (hierarchy_epoch >= 1);

            INSERT INTO org.org_tree_meta (id, hierarchy_epoch) VALUES (1, 1)
                ON CONFLICT (id) DO NOTHING;
        SQL);

        // 3.2 org.org_users (H1: NO DEFAULT uuidv7() — id === cp_identities.id; H3: non-unique phone)
        $schema->create('org.org_users', static function (Blueprint $table): void {
            $table->uuid('id')->primary(); // H1: strictly cp_identities.id
            $table->text('email');
            $table->text('email_normalized')->storedAs('lower(btrim(email))');
            $table->text('phone')->nullable(); // H3: NO UNIQUE
            $table->text('full_name');
            $table->text('avatar_url')->nullable();
            $table->text('locale')->default('ru');
            $table->text('timezone')->default('Europe/Moscow');
            $table->text('status')->default('active');
            $table->boolean('is_company_owner')->default(false);
            $table->text('seat_state')->default('active');
            $table->timestampTz('seat_frozen_at')->nullable();
            $table->bigInteger('profile_version')->default(1);
            $table->bigInteger('revocation_epoch')->default(0);
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('deleted_at')->nullable();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE org.org_users
                ADD CONSTRAINT chk_org_users_status
                    CHECK (status IN ('invited', 'active', 'suspended', 'removed')),
                ADD CONSTRAINT chk_org_users_seat_state
                    CHECK (seat_state IN ('active', 'frozen_over_quota', 'deactivated')),
                ADD CONSTRAINT chk_org_users_owner_never_frozen
                    CHECK (NOT (is_company_owner AND seat_state = 'frozen_over_quota'));

            CREATE UNIQUE INDEX uq_org_users_email_active
                ON org.org_users (email_normalized)
                WHERE deleted_at IS NULL;

            CREATE INDEX idx_org_users_status_active
                ON org.org_users (status, id)
                WHERE deleted_at IS NULL;
        SQL);

        // 3.3 org.org_companies (L2 Holding -> Legal Entity -> Branch via ext.ltree; non-unique INN/KPP/OGRN)
        $schema->create('org.org_companies', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('parent_company_id')->nullable();
            $table->text('label')->unique('uq_org_companies_label');
            $table->text('kind');
            $table->text('name');
            $table->text('short_name')->nullable();
            $table->string('inn', 12)->nullable();  // Non-unique per H3 / multi-branch RF orgs
            $table->string('kpp', 9)->nullable();   // Non-unique; allows uppercase Latin A-Z in pos 5-6
            $table->string('ogrn', 15)->nullable(); // Non-unique
            $table->boolean('is_holding_root')->default(false);
            $table->boolean('is_primary')->default(false);
            $table->text('quota_freeze_status')->default('active');
            $table->timestampTz('quota_frozen_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('deleted_at')->nullable();

            $table->foreign('parent_company_id', 'fk_org_companies_parent')
                ->references('id')->on('org.org_companies')->restrictOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE org.org_companies
                ADD COLUMN path ext.ltree NOT NULL,
                ADD CONSTRAINT chk_org_companies_label
                    CHECK (label ~ '^c_[0-9a-f]{32}$'),
                ADD CONSTRAINT chk_org_companies_kind
                    CHECK (kind IN ('holding_root', 'legal_entity', 'branch')),
                ADD CONSTRAINT chk_org_companies_kpp
                    CHECK (kpp IS NULL OR kpp ~ '^[0-9]{4}[0-9A-Z]{2}[0-9]{3}$'),
                ADD CONSTRAINT chk_org_companies_quota_freeze
                    CHECK (quota_freeze_status IN ('active', 'read_only_over_quota', 'archived')),
                ADD CONSTRAINT chk_org_companies_holding_root
                    CHECK (NOT is_holding_root OR (parent_company_id IS NULL AND kind = 'holding_root'));

            CREATE UNIQUE INDEX uq_org_companies_holding_root_active
                ON org.org_companies (is_holding_root)
                WHERE is_holding_root = true AND deleted_at IS NULL;

            CREATE UNIQUE INDEX uq_org_companies_primary_active
                ON org.org_companies (is_primary)
                WHERE is_primary = true AND deleted_at IS NULL;

            CREATE INDEX idx_org_companies_path_gist
                ON org.org_companies USING gist (path ext.gist_ltree_ops(siglen=64));
            CREATE INDEX idx_org_companies_path_btree
                ON org.org_companies USING btree (path);
        SQL);

        // 3.4 org.org_company_members
        $schema->create('org.org_company_members', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('user_id');
            $table->boolean('is_default')->default(false);
            $table->timestampTz('joined_at')->useCurrent();
            $table->timestampTz('deleted_at')->nullable();

            $table->foreign('company_id', 'fk_org_company_members_company')
                ->references('id')->on('org.org_companies')->restrictOnDelete();
            $table->foreign('user_id', 'fk_org_company_members_user')
                ->references('id')->on('org.org_users')->restrictOnDelete();

            $table->unique(['company_id', 'user_id'], 'uq_org_company_members_pair');
        });

        $db->unprepared(<<<'SQL'
            CREATE UNIQUE INDEX uq_org_company_members_default_per_user
                ON org.org_company_members (user_id)
                WHERE is_default = true AND deleted_at IS NULL;

            CREATE INDEX idx_org_company_members_user_company_active
                ON org.org_company_members (user_id, company_id)
                WHERE deleted_at IS NULL;
        SQL);

        // 3.5 org.org_departments (ltree hierarchy within company)
        $schema->create('org.org_departments', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('parent_id')->nullable();
            $table->text('label');
            $table->text('name');
            $table->text('code')->nullable();
            $table->uuid('head_user_id')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('deleted_at')->nullable();

            $table->foreign('company_id', 'fk_org_departments_company')
                ->references('id')->on('org.org_companies')->restrictOnDelete();
            $table->foreign('head_user_id', 'fk_org_departments_head')
                ->references('id')->on('org.org_users')->nullOnDelete();

            $table->unique(['company_id', 'id'], 'uq_org_departments_company_id');
            $table->unique(['company_id', 'label'], 'uq_org_departments_company_label');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE org.org_departments
                ADD COLUMN path ext.ltree NOT NULL,
                ADD CONSTRAINT chk_org_departments_label
                    CHECK (label ~ '^d_[0-9a-f]{32}$'),
                ADD CONSTRAINT fk_org_departments_parent_scoped
                    FOREIGN KEY (company_id, parent_id)
                    REFERENCES org.org_departments (company_id, id)
                    ON DELETE RESTRICT;

            CREATE INDEX idx_org_departments_parent_active
                ON org.org_departments (company_id, parent_id)
                WHERE deleted_at IS NULL;

            CREATE INDEX idx_org_departments_company_path_gist
                ON org.org_departments USING gist (company_id ext.gist_uuid_ops, path ext.gist_ltree_ops(siglen=64));
        SQL);

        // 3.6 org.org_dept_closure (L2-16: trigger-maintained with company-qualified FKs; 0 runtime DML)
        $schema->create('org.org_dept_closure', static function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->uuid('ancestor_id');
            $table->uuid('descendant_id');
            $table->smallInteger('depth');

            $table->primary(['company_id', 'ancestor_id', 'descendant_id'], 'pk_org_dept_closure');
            $table->foreign('company_id', 'fk_org_dept_closure_company')
                ->references('id')->on('org.org_companies')->restrictOnDelete();

            $table->index(['company_id', 'descendant_id', 'ancestor_id'], 'idx_org_dept_closure_desc');
            $table->index(['company_id', 'ancestor_id'], 'idx_org_dept_closure_company_anc');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE org.org_dept_closure
                ADD CONSTRAINT chk_org_dept_closure_depth
                    CHECK (depth >= 0 AND (depth = 0) = (ancestor_id = descendant_id)),
                -- L2-16: Company-qualified composite FKs enforce same-company endpoints
                ADD CONSTRAINT fk_org_dept_closure_anc_scoped
                    FOREIGN KEY (company_id, ancestor_id)
                    REFERENCES org.org_departments (company_id, id)
                    ON DELETE CASCADE,
                ADD CONSTRAINT fk_org_dept_closure_desc_scoped
                    FOREIGN KEY (company_id, descendant_id)
                    REFERENCES org.org_departments (company_id, id)
                    ON DELETE CASCADE;
        SQL);

        // 3.7 org.org_department_members (N:M department membership + single primary per company)
        $schema->create('org.org_department_members', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('department_id');
            $table->uuid('user_id');
            $table->text('role')->default('member');
            $table->boolean('is_primary')->default(false);
            $table->timestampTz('joined_at')->useCurrent();

            $table->foreign('company_id', 'fk_org_dept_members_company')
                ->references('id')->on('org.org_companies')->restrictOnDelete();
            $table->foreign('user_id', 'fk_org_dept_members_user')
                ->references('id')->on('org.org_users')->restrictOnDelete();

            $table->unique(['company_id', 'department_id', 'user_id'], 'uq_org_dept_members_triple');
            $table->index(['company_id', 'user_id', 'department_id'], 'idx_org_dept_members_user_lookup');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE org.org_department_members
                ADD CONSTRAINT chk_org_dept_members_role
                    CHECK (role IN ('member', 'head', 'deputy')),
                ADD CONSTRAINT fk_org_dept_members_dept_scoped
                    FOREIGN KEY (company_id, department_id)
                    REFERENCES org.org_departments (company_id, id)
                    ON DELETE CASCADE;

            CREATE UNIQUE INDEX uq_org_dept_members_single_primary
                ON org.org_department_members (company_id, user_id)
                WHERE is_primary = true;
        SQL);

        // 3.8 org.org_invitations (H4: delivery_email is transport-only; invite binds authenticated cp_identities.id)
        $schema->create('org.org_invitations', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->text('delivery_email');
            $table->binary('token_hash')->unique('uq_org_invitations_token_hash');
            $table->uuid('intended_role_id'); // Logical ref to access.acc_roles.id (V3)
            $table->uuid('department_id')->nullable();
            $table->uuid('invited_by_user_id');
            $table->uuid('accepted_by_identity_id')->nullable();
            $table->text('status')->default('pending');
            $table->timestampTz('expires_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('company_id', 'fk_org_invitations_company')
                ->references('id')->on('org.org_companies')->cascadeOnDelete();
            $table->foreign('invited_by_user_id', 'fk_org_invitations_inviter')
                ->references('id')->on('org.org_users')->restrictOnDelete();

            $table->index(['company_id', 'status', 'expires_at'], 'idx_org_invitations_company_status');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE org.org_invitations
                ADD CONSTRAINT chk_org_invitations_hash_len
                    CHECK (octet_length(token_hash) = 32),
                ADD CONSTRAINT chk_org_invitations_status
                    CHECK (status IN ('pending', 'accepted', 'revoked', 'expired')),
                ADD CONSTRAINT fk_org_invitations_dept_scoped
                    FOREIGN KEY (company_id, department_id)
                    REFERENCES org.org_departments (company_id, id)
                    ON DELETE SET NULL (department_id);
        SQL);

        // 3.9 org.org_settings (scoped account|company|user with fixed WITH CHECK)
        $schema->create('org.org_settings', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->text('scope_level');
            $table->uuid('company_id')->nullable();
            $table->uuid('user_id')->nullable();
            $table->text('setting_key');
            $table->jsonb('value_json');
            $table->boolean('is_sensitive')->default(false);
            $table->uuid('updated_by')->nullable();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('company_id', 'fk_org_settings_company')
                ->references('id')->on('org.org_companies')->cascadeOnDelete();
            $table->foreign('user_id', 'fk_org_settings_user')
                ->references('id')->on('org.org_users')->cascadeOnDelete();
            $table->foreign('updated_by', 'fk_org_settings_updater')
                ->references('id')->on('org.org_users')->nullOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE org.org_settings
                ADD CONSTRAINT chk_org_settings_scope
                    CHECK (scope_level IN ('account', 'company', 'user')),
                ADD CONSTRAINT chk_org_settings_key
                    CHECK (setting_key ~ '^[a-z0-9][a-z0-9._-]{1,127}$'),
                ADD CONSTRAINT chk_org_settings_scope_columns
                    CHECK (
                        (scope_level = 'account' AND company_id IS NULL AND user_id IS NULL)
                        OR (scope_level = 'company' AND company_id IS NOT NULL AND user_id IS NULL)
                        OR (scope_level = 'user' AND company_id IS NOT NULL AND user_id IS NOT NULL)
                    );

            CREATE UNIQUE INDEX uq_org_settings_account
                ON org.org_settings (setting_key)
                WHERE scope_level = 'account';
            CREATE UNIQUE INDEX uq_org_settings_company
                ON org.org_settings (company_id, setting_key)
                WHERE scope_level = 'company';
            CREATE UNIQUE INDEX uq_org_settings_user
                ON org.org_settings (company_id, user_id, setting_key)
                WHERE scope_level = 'user';
        SQL);

        // 3.10 org.org_entitlement_cache (L3 Ed25519 snapshot fallback; exempt from V5 RLS)
        $schema->create('org.org_entitlement_cache', static function (Blueprint $table): void {
            $table->smallInteger('id')->default(1)->primary();
            $table->uuid('account_id');
            $table->bigInteger('policy_epoch');
            $table->text('schema_version')->default('entitlement.snapshot.v1');
            $table->text('base_plan_version');
            $table->text('org_mode');
            $table->jsonb('payload_json');
            $table->text('payload_jcs');
            $table->text('key_id');
            $table->char('ed25519_sig', 128);
            $table->timestampTz('issued_at');
            $table->timestampTz('expires_at');
            $table->timestampTz('stale_until');
            $table->timestampTz('synced_at')->useCurrent();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE org.org_entitlement_cache
                ADD CONSTRAINT chk_org_entitlement_cache_singleton CHECK (id = 1),
                ADD CONSTRAINT chk_org_entitlement_cache_epoch CHECK (policy_epoch > 0),
                ADD CONSTRAINT chk_org_entitlement_cache_org_mode CHECK (org_mode IN ('single', 'holding')),
                ADD CONSTRAINT chk_org_entitlement_cache_window CHECK (expires_at > issued_at AND stale_until >= expires_at);
        SQL);

        // 3.11 Packman Module Registry (org.mod_modules, org.mod_records, org.mod_lifecycle_log)
        $schema->create('org.mod_modules', static function (Blueprint $table): void {
            $table->string('name', 160)->primary();
            $table->string('version', 64);
            $table->text('state')->default('disabled');
            $table->jsonb('meta')->default(DB::raw("'{}'::jsonb"));
            $table->timestampTz('installed_at')->nullable();
            $table->timestampTz('updated_at')->useCurrent();
        });

        $schema->create('org.mod_records', static function (Blueprint $table): void {
            $table->bigIncrements('seq');
            $table->string('module_name', 160); // Real Packman column (NOT module_slug)
            $table->text('record_type');
            $table->text('record_key');
            $table->jsonb('meta')->default(DB::raw("'{}'::jsonb"));
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['module_name', 'record_type', 'record_key'], 'uq_mod_records_key');
        });

        $schema->create('org.mod_lifecycle_log', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->string('module_name', 160);
            $table->text('action');
            $table->uuid('actor_id')->nullable();
            $table->jsonb('details_json')->default(DB::raw("'{}'::jsonb"));
            $table->timestampTz('created_at')->useCurrent();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE org.mod_modules
                ADD CONSTRAINT chk_mod_modules_state
                    CHECK (state IN ('enabled', 'disabled', 'archived', 'purged'));
            ALTER TABLE org.mod_records
                ADD CONSTRAINT chk_mod_records_type
                    CHECK (record_type IN ('table', 'column', 'index', 'role', 'permission', 'menu', 'setting', 'seed', 'blueprint', 'feature_flag', 'other'));
        SQL);

        // =====================================================================
        // 4. SECURITY DEFINER `org.resolve_visible_companies(uuid, uuid, text)`
        //    + Hierarchy Epoch & Department Closure Maintenance Triggers
        //    (L2-02 / L2-12 / L2-15 / L2-16: Execute definer ownership assignment and
        //    GRANT EXECUTE strictly inside the privileged DBA bootstrap step BEFORE the
        //    cell migrator creates triggers as crm_core_owner — never transfer definer
        //    ownership under an unprivileged cell migrator role.)
        // =====================================================================
        $db->unprepared(<<<'SQL'
            -- Narrow least-privilege grants for `org_tree_reader` (documented write exceptions L2-37:
            -- org_tree_meta epoch bump + org_dept_closure trigger maintenance ONLY)
            GRANT SELECT ON org.org_companies, org.org_company_members, org.org_departments, org.org_entitlement_cache
                TO org_tree_reader;
            GRANT SELECT, UPDATE (hierarchy_epoch, updated_at) ON org.org_tree_meta
                TO org_tree_reader;
            GRANT SELECT, INSERT, UPDATE, DELETE ON org.org_dept_closure
                TO org_tree_reader;

            -- Non-definer guard preventing cross-company department moves (L2-16)
            CREATE OR REPLACE FUNCTION org.trg_org_departments_immutable_company()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF NEW.company_id IS DISTINCT FROM OLD.company_id THEN
                    RAISE EXCEPTION 'org_departments.company_id is immutable after creation'
                        USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER trg_org_departments_immutable_company
                BEFORE UPDATE OF company_id ON org.org_departments
                FOR EACH ROW
                EXECUTE FUNCTION org.trg_org_departments_immutable_company();
        SQL);

        $bootstrapDb->unprepared(<<<'SQL'
            -- Privileged DBA bootstrap step (flexcrm_bootstrap_admin): install org_tree_reader-owned
            -- SECURITY DEFINER helpers & trigger functions and GRANT EXECUTE to crm_core_owner BEFORE
            -- the cell migrator creates triggers as crm_core_owner (L2-02).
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

            GRANT CREATE ON SCHEMA org TO org_tree_reader;
            SET LOCAL ROLE org_tree_reader;

            -- 4.1 Exact 3-arg `org.resolve_visible_companies(uuid, uuid, text)` (L2-12, V2)
            --     Unconditionally rejects absent (NULL/empty) OR mismatched flexcrm.actor_id!
            --     Authenticated entry point access.init_tenant_tx_ctx_v1 sets flexcrm.actor_id first.
            CREATE OR REPLACE FUNCTION org.resolve_visible_companies(
                p_actor_id uuid,
                p_root_company_id uuid,
                p_mode text
            ) RETURNS uuid[]
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, org, ext, pg_temp
            AS $$
                SELECT CASE
                    -- L2-12: Unconditionally reject absent (NULL/empty) OR mismatched flexcrm.actor_id
                    WHEN p_actor_id IS NULL
                         OR NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '') IS NULL
                         OR p_actor_id IS DISTINCT FROM pg_catalog.current_setting('flexcrm.actor_id', true)::uuid
                        THEN ARRAY[]::uuid[]
                    WHEN p_mode = 'scoped' THEN COALESCE(ARRAY(
                        SELECT m.company_id
                        FROM org.org_company_members m
                        JOIN org.org_companies c
                          ON c.id = m.company_id AND c.deleted_at IS NULL
                        WHERE m.user_id = p_actor_id
                          AND m.company_id = p_root_company_id
                          AND m.deleted_at IS NULL
                    ), ARRAY[]::uuid[])
                    WHEN p_mode = 'holding_subtree' THEN COALESCE(ARRAY(
                        SELECT child.id
                        FROM org.org_company_members m
                        JOIN org.org_companies root
                          ON root.id = m.company_id AND root.deleted_at IS NULL
                        JOIN org.org_companies child
                          ON child.path <@ root.path AND child.deleted_at IS NULL
                        WHERE m.user_id = p_actor_id
                          AND m.company_id = p_root_company_id
                          AND m.deleted_at IS NULL
                    ), ARRAY[]::uuid[])
                    WHEN p_mode = 'holding_all' THEN COALESCE(ARRAY(
                        SELECT c.id
                        FROM org.org_companies c
                        WHERE c.deleted_at IS NULL
                          AND EXISTS (
                              SELECT 1
                              FROM org.org_company_members m
                              JOIN org.org_companies hr
                                ON hr.id = m.company_id
                               AND hr.is_holding_root = true
                               AND hr.deleted_at IS NULL
                              WHERE m.user_id = p_actor_id
                                AND m.deleted_at IS NULL
                          )
                    ), ARRAY[]::uuid[])
                    ELSE ARRAY[]::uuid[]
                END;
            $$;

            -- 4.2 Hierarchy mutation epoch advance on org_tree_meta.hierarchy_epoch (L2-15, V2)
            CREATE OR REPLACE FUNCTION org.trg_org_tree_bump_epoch()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, org, pg_temp
            AS $$
            BEGIN
                UPDATE org.org_tree_meta
                   SET hierarchy_epoch = hierarchy_epoch + 1,
                       updated_at = clock_timestamp()
                 WHERE id = 1;
                RETURN NULL;
            END;
            $$;

            -- 4.3a L2-16: Statement-level AFTER INSERT transition-table closure maintenance
            --      Uses REFERENCING NEW TABLE AS new_rows + recursive CTE over org.org_departments
            --      for affected companies so multi-row child-first inserts NEVER miss parent ancestors!
            CREATE OR REPLACE FUNCTION org.trg_org_departments_closure_insert_fn()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, org, ext, pg_temp
            AS $$
            DECLARE
                v_has_cycle boolean := false;
            BEGIN
                WITH RECURSIVE affected_companies AS (
                    SELECT DISTINCT company_id FROM new_rows
                ),
                chain AS (
                    SELECT nr.company_id,
                           nr.id AS ancestor_id,
                           nr.id AS descendant_id,
                           0::smallint AS depth,
                           nr.parent_id AS next_parent_id,
                           ARRAY[nr.id] AS visited_ids,
                           false AS is_cycle
                      FROM new_rows nr
                    UNION ALL
                    SELECT c.company_id,
                           p.id AS ancestor_id,
                           c.descendant_id,
                           (c.depth + 1)::smallint AS depth,
                           p.parent_id AS next_parent_id,
                           c.visited_ids || p.id,
                           (p.id = ANY(c.visited_ids)) AS is_cycle
                      FROM chain c
                      JOIN affected_companies ac
                        ON ac.company_id = c.company_id
                      JOIN org.org_departments p
                        ON p.company_id = c.company_id
                       AND p.id = c.next_parent_id
                     WHERE NOT c.is_cycle
                       AND c.depth < 64
                )
                SELECT EXISTS (SELECT 1 FROM chain WHERE is_cycle) INTO v_has_cycle;

                IF v_has_cycle THEN
                    RAISE EXCEPTION 'org_dept_cycle_detected: cyclic parent chain in inserted departments'
                        USING ERRCODE = '23514';
                END IF;

                WITH RECURSIVE affected_companies AS (
                    SELECT DISTINCT company_id FROM new_rows
                ),
                chain AS (
                    SELECT nr.company_id,
                           nr.id AS ancestor_id,
                           nr.id AS descendant_id,
                           0::smallint AS depth,
                           nr.parent_id AS next_parent_id,
                           ARRAY[nr.id] AS visited_ids
                      FROM new_rows nr
                    UNION ALL
                    SELECT c.company_id,
                           p.id AS ancestor_id,
                           c.descendant_id,
                           (c.depth + 1)::smallint AS depth,
                           p.parent_id AS next_parent_id,
                           c.visited_ids || p.id
                      FROM chain c
                      JOIN affected_companies ac
                        ON ac.company_id = c.company_id
                      JOIN org.org_departments p
                        ON p.company_id = c.company_id
                       AND p.id = c.next_parent_id
                     WHERE NOT (p.id = ANY(c.visited_ids))
                       AND c.depth < 64
                )
                INSERT INTO org.org_dept_closure (company_id, ancestor_id, descendant_id, depth)
                SELECT company_id, ancestor_id, descendant_id, depth
                  FROM chain
                ON CONFLICT (company_id, ancestor_id, descendant_id) DO NOTHING;

                RETURN NULL;
            END;
            $$;

            -- 4.3b L2-16: Atomic org_dept_closure reparent maintenance on AFTER UPDATE OF parent_id
            CREATE OR REPLACE FUNCTION org.trg_org_departments_closure_reparent_fn()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, org, ext, pg_temp
            AS $$
            BEGIN
                IF NEW.parent_id IS DISTINCT FROM OLD.parent_id THEN
                    IF NEW.parent_id IS NOT NULL AND EXISTS (
                        SELECT 1
                          FROM org.org_dept_closure c
                         WHERE c.company_id = NEW.company_id
                           AND c.ancestor_id = NEW.id
                           AND c.descendant_id = NEW.parent_id
                    ) THEN
                        RAISE EXCEPTION 'org_dept_cycle_detected: cannot reparent % under descendant %',
                            NEW.id, NEW.parent_id
                            USING ERRCODE = '23514';
                    END IF;

                    -- Detach old ancestors above the moved subtree (MVCC snapshot sees pre-DELETE state)
                    DELETE FROM org.org_dept_closure c
                     WHERE c.company_id = NEW.company_id
                       AND EXISTS (
                           SELECT 1
                             FROM org.org_dept_closure sub
                            WHERE sub.company_id = NEW.company_id
                              AND sub.ancestor_id = NEW.id
                              AND sub.descendant_id = c.descendant_id
                       )
                       AND EXISTS (
                           SELECT 1
                             FROM org.org_dept_closure sup
                            WHERE sup.company_id = NEW.company_id
                              AND sup.descendant_id = NEW.id
                              AND sup.ancestor_id <> NEW.id
                              AND sup.ancestor_id = c.ancestor_id
                       );

                    -- Re-attach moved subtree under new parent
                    IF NEW.parent_id IS NOT NULL THEN
                        INSERT INTO org.org_dept_closure (company_id, ancestor_id, descendant_id, depth)
                        SELECT NEW.company_id, sup.ancestor_id, sub.descendant_id, sup.depth + sub.depth + 1
                          FROM org.org_dept_closure sup
                          CROSS JOIN org.org_dept_closure sub
                         WHERE sup.company_id = NEW.company_id
                           AND sup.descendant_id = NEW.parent_id
                           AND sub.company_id = NEW.company_id
                           AND sub.ancestor_id = NEW.id
                        ON CONFLICT (company_id, ancestor_id, descendant_id) DO NOTHING;
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$;

            REVOKE ALL ON FUNCTION org.resolve_visible_companies(uuid, uuid, text) FROM PUBLIC;
            REVOKE ALL ON FUNCTION org.trg_org_tree_bump_epoch() FROM PUBLIC;
            REVOKE ALL ON FUNCTION org.trg_org_departments_closure_insert_fn() FROM PUBLIC;
            REVOKE ALL ON FUNCTION org.trg_org_departments_closure_reparent_fn() FROM PUBLIC;

            -- L2-12: Grant EXECUTE on resolve_visible_companies to all 4 tenant cell runtime/worker roles
            GRANT EXECUTE ON FUNCTION org.resolve_visible_companies(uuid, uuid, text)
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance,
                   office_files_runtime, office_files_worker,
                   comms_social_runtime, comms_social_worker,
                   ai_gateway_runtime, ai_gateway_worker;

            -- L2-02: Grant EXECUTE on definer trigger functions to table owner/migrator BEFORE CREATE TRIGGER
            GRANT EXECUTE ON FUNCTION org.trg_org_tree_bump_epoch()
                TO crm_core_owner, crm_core_migrator;
            GRANT EXECUTE ON FUNCTION org.trg_org_departments_closure_insert_fn()
                TO crm_core_owner, crm_core_migrator;
            GRANT EXECUTE ON FUNCTION org.trg_org_departments_closure_reparent_fn()
                TO crm_core_owner, crm_core_migrator;

            RESET ROLE;
            REVOKE CREATE ON SCHEMA org FROM org_tree_reader;
        SQL);

        $db->unprepared(<<<'SQL'
            -- Cell migrator creates triggers strictly as crm_core_owner AFTER privileged DBA bootstrap granted EXECUTE
            SET LOCAL ROLE crm_core_owner;

            CREATE TRIGGER trg_org_companies_bump_epoch
                AFTER INSERT OR UPDATE OF parent_company_id, path, deleted_at OR DELETE
                ON org.org_companies
                FOR EACH STATEMENT
                EXECUTE FUNCTION org.trg_org_tree_bump_epoch();

            CREATE TRIGGER trg_org_departments_bump_epoch
                AFTER INSERT OR UPDATE OF parent_id, path, deleted_at OR DELETE
                ON org.org_departments
                FOR EACH STATEMENT
                EXECUTE FUNCTION org.trg_org_tree_bump_epoch();

            CREATE TRIGGER trg_org_departments_closure_insert
                AFTER INSERT ON org.org_departments
                REFERENCING NEW TABLE AS new_rows
                FOR EACH STATEMENT
                EXECUTE FUNCTION org.trg_org_departments_closure_insert_fn();

            CREATE TRIGGER trg_org_departments_closure_reparent
                AFTER UPDATE OF parent_id ON org.org_departments
                FOR EACH ROW
                EXECUTE FUNCTION org.trg_org_departments_closure_reparent_fn();

            RESET ROLE;
        SQL);

        // =====================================================================
        // 5. ENABLE + FORCE RLS Policies (L2-01 Outer ::uuid[] Cast, L2-06
        //    Command-Specific 4-Policy Template A, L2-18 org_settings account_id Guard)
        // =====================================================================
        $db->unprepared(<<<'SQL'
            -- 5.1 org_users (self-service UPDATE limited to profile columns via L2-15 grants)
            ALTER TABLE org.org_users ENABLE ROW LEVEL SECURITY;
            ALTER TABLE org.org_users FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_org_users_select ON org.org_users
                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL);

            CREATE POLICY p_org_users_update_self ON org.org_users
                AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                )
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                );

            CREATE POLICY p_org_users_system ON org.org_users
                AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- 5.2 org_companies (command-specific SELECT/INSERT/UPDATE/DELETE; L2-01 & L2-06)
            ALTER TABLE org.org_companies ENABLE ROW LEVEL SECURITY;
            ALTER TABLE org.org_companies FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_org_companies_select ON org.org_companies
                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_org_companies_insert ON org.org_companies
                AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND (
                        id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                        OR (
                            parent_company_id IS NOT NULL
                            AND parent_company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                        )
                    )
                );

            CREATE POLICY p_org_companies_update ON org.org_companies
                AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                )
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_org_companies_delete ON org.org_companies
                AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_org_companies_system ON org.org_companies
                AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- 5.3 org_company_members (intentional actor self-read OR branch on SELECT; command-specific writes)
            ALTER TABLE org.org_company_members ENABLE ROW LEVEL SECURITY;
            ALTER TABLE org.org_company_members FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_org_company_members_select ON org.org_company_members
                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND (
                        user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                        OR company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    )
                );

            CREATE POLICY p_org_company_members_insert ON org.org_company_members
                AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_org_company_members_update ON org.org_company_members
                AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                )
                WITH CHECK (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_org_company_members_delete ON org.org_company_members
                AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_org_company_members_system ON org.org_company_members
                AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- 5.4 Command-Specific 4-Policy Template A (L2-01 & L2-06) on company-owned org tables
            DO $$
            DECLARE
                v_tbl text;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY[
                    'org_departments',
                    'org_department_members',
                    'org_invitations'
                ] LOOP
                    EXECUTE format('ALTER TABLE org.%I ENABLE ROW LEVEL SECURITY', v_tbl);
                    EXECUTE format('ALTER TABLE org.%I FORCE  ROW LEVEL SECURITY', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON org.%I
                            AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                            USING (
                                company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_select', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON org.%I
                            AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                            WITH CHECK (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_insert', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON org.%I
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
                        CREATE POLICY %I ON org.%I
                            AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                            USING (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_delete', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON org.%I
                            AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_tbl);
                END LOOP;
            END;
            $$;

            -- 5.4b org.org_dept_closure (L2-16: SELECT-only for runtime/worker; trigger-maintained)
            ALTER TABLE org.org_dept_closure ENABLE ROW LEVEL SECURITY;
            ALTER TABLE org.org_dept_closure FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_org_dept_closure_select ON org.org_dept_closure
                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_org_dept_closure_system ON org.org_dept_closure
                AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- 5.5 org.org_settings — L2-18: Command-specific SELECT/INSERT/UPDATE/DELETE with
            --     mandatory `flexcrm.account_id` guard on EVERY branch (documented shared-row OR exception)
            ALTER TABLE org.org_settings ENABLE ROW LEVEL SECURITY;
            ALTER TABLE org.org_settings FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_org_settings_select ON org.org_settings
                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND (
                        scope_level = 'account'
                        OR (
                            company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            AND (
                                scope_level = 'company'
                                OR (
                                    scope_level = 'user'
                                    AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                                )
                            )
                        )
                    )
                );

            CREATE POLICY p_org_settings_insert ON org.org_settings
                AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND (
                        (
                            scope_level = 'account'
                            AND company_id IS NULL
                            AND user_id IS NULL
                            AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all'
                        )
                        OR (
                            company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            AND (
                                (scope_level = 'company' AND user_id IS NULL)
                                OR (
                                    scope_level = 'user'
                                    AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                                )
                            )
                        )
                    )
                );

            CREATE POLICY p_org_settings_update ON org.org_settings
                AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND (
                        (
                            scope_level = 'account'
                            AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all'
                        )
                        OR (
                            company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            AND (
                                scope_level = 'company'
                                OR (
                                    scope_level = 'user'
                                    AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                                )
                            )
                        )
                    )
                )
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND (
                        (
                            scope_level = 'account'
                            AND company_id IS NULL
                            AND user_id IS NULL
                            AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all'
                        )
                        OR (
                            company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            AND (
                                (scope_level = 'company' AND user_id IS NULL)
                                OR (
                                    scope_level = 'user'
                                    AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                                )
                            )
                        )
                    )
                );

            CREATE POLICY p_org_settings_delete ON org.org_settings
                AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND (
                        (
                            scope_level = 'account'
                            AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all'
                        )
                        OR (
                            company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            AND (
                                scope_level = 'company'
                                OR (
                                    scope_level = 'user'
                                    AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                                )
                            )
                        )
                    )
                );

            CREATE POLICY p_org_settings_system ON org.org_settings
                AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- 5.6 Packman mod_* tables (ENABLE+FORCE RLS)
            DO $$
            DECLARE
                v_tbl text;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY['mod_modules', 'mod_records', 'mod_lifecycle_log'] LOOP
                    EXECUTE format('ALTER TABLE org.%I ENABLE ROW LEVEL SECURITY', v_tbl);
                    EXECUTE format('ALTER TABLE org.%I FORCE  ROW LEVEL SECURITY', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON org.%I
                            AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                            USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL)
                    $p$, 'p_' || v_tbl || '_select', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON org.%I
                            AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_tbl);
                END LOOP;
            END;
            $$;

            -- 5.7 Least-privilege grants (L2-15 column-level UPDATE on org_users & RO org_tree_meta;
            --     L2-16 RO org_dept_closure; L2-37 full archiver/replicator reads + default privileges)
            REVOKE ALL ON ALL TABLES IN SCHEMA org FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA org TO crm_core_runtime, crm_core_worker;

            -- L2-15: Column-level self-service UPDATE on org_users (NEVER is_company_owner/seat_state/revocation_epoch/deleted_at)
            REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON org.org_users FROM crm_core_runtime;
            GRANT SELECT ON org.org_users TO crm_core_runtime;
            GRANT UPDATE (full_name, avatar_url, phone, locale, timezone, last_seen_at, updated_at)
                ON org.org_users TO crm_core_runtime;

            -- L2-15: Revoke runtime & worker DML on RLS-exempt singleton org_tree_meta (maintained by definer trigger)
            REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON org.org_tree_meta FROM crm_core_runtime, crm_core_worker;
            GRANT SELECT ON org.org_tree_meta TO crm_core_runtime, crm_core_worker;

            -- L2-16: Revoke runtime & worker DML on org_dept_closure (maintained by definer trigger)
            REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON org.org_dept_closure FROM crm_core_runtime, crm_core_worker;
            GRANT SELECT ON org.org_dept_closure TO crm_core_runtime, crm_core_worker;

            -- L3 Ed25519 entitlement cache: RO for runtime
            REVOKE INSERT, UPDATE, DELETE ON org.org_entitlement_cache FROM crm_core_runtime;
            REVOKE TRUNCATE ON ALL TABLES IN SCHEMA org FROM crm_core_runtime, crm_core_worker;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA org TO crm_core_runtime, crm_core_worker;

            -- L2-37: Archiver & logical replicator read grants + future objects (owner AND migrator)
            GRANT SELECT ON ALL TABLES IN SCHEMA org TO flexcrm_archiver, flexcrm_replicator;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA org TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA org
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA org
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA org
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA org
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
        SQL);
    }

    public function down(): void
    {
        $conn = $this->getConnection() ?? (string) config('database.default');
        $this->assertDisposableDownAllowed($conn);

        $db = DB::connection($conn);
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS org.resolve_visible_companies(uuid, uuid, text);

            DROP TABLE IF EXISTS org.mod_lifecycle_log;
            DROP TABLE IF EXISTS org.mod_records;
            DROP TABLE IF EXISTS org.mod_modules;
            DROP TABLE IF EXISTS org.org_entitlement_cache;
            DROP TABLE IF EXISTS org.org_settings;
            DROP TABLE IF EXISTS org.org_invitations;
            DROP TABLE IF EXISTS org.org_department_members;
            DROP TABLE IF EXISTS org.org_dept_closure;
            DROP TABLE IF EXISTS org.org_departments;
            DROP TABLE IF EXISTS org.org_company_members;
            DROP TABLE IF EXISTS org.org_companies;
            DROP TABLE IF EXISTS org.org_users;
            DROP TABLE IF EXISTS org.org_tree_meta;

            DROP FUNCTION IF EXISTS org.trg_org_departments_closure_reparent_fn();
            DROP FUNCTION IF EXISTS org.trg_org_departments_closure_insert_fn();
            DROP FUNCTION IF EXISTS org.trg_org_departments_immutable_company();
            DROP FUNCTION IF EXISTS org.trg_org_tree_bump_epoch();

            DROP TABLE IF EXISTS public.tenant_binding;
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
