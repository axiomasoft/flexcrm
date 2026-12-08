<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reference Laravel 13.44+ Migration (Control Plane — Plane 1 `flexcrm_control`).
 *
 * Scope:
 *  - Schemas `identity` (7 tables: Global Identity H1–H4) and `provisioning`
 *    (7 host tables; the 8 upstream `tenant_pg_*` tables are installed via
 *    host wrapper on `tenant_pg_catalog` with `packman.schema.auto_load_migrations = false`).
 *  - Zero tables in `public` (verified by catalog gate `V1`).
 *  - Zero cross-schema SQL foreign keys (verified by catalog gate `V3`).
 *  - Forward-only in production; `down()` enforces the 4-factor `TestResourceGuard`.
 *
 * @see plan/specs/ddl/01-central.md
 * @see plan/decisions/02-tenancy-provisioning-org.md (ADR-011, ADR-015, ADR-016, ADR-017, ADR-018)
 */
return new class extends Migration
{
    /** @var string|null */
    protected $connection = 'control_plane';

    public function up(): void
    {
        $conn = $this->getConnection();
        $db = DB::connection($conn);
        $schema = Schema::connection($conn);

        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';

            DO $guard$
            BEGIN
                IF current_setting('server_version_num')::integer / 10000 <> 19 THEN
                    RAISE EXCEPTION 'Control plane migrations require PostgreSQL 19';
                END IF;
            END;
            $guard$;

            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = pg_catalog, pg_temp;

            REVOKE CREATE ON SCHEMA public FROM PUBLIC;

            CREATE SCHEMA IF NOT EXISTS identity AUTHORIZATION cp_owner;
            CREATE SCHEMA IF NOT EXISTS provisioning AUTHORIZATION cp_owner;

            DO $guard$
            BEGIN
                IF EXISTS (
                    SELECT FROM pg_catalog.pg_depend d
                    JOIN pg_catalog.pg_namespace n ON n.oid = d.refobjid
                    WHERE d.refclassid = 'pg_catalog.pg_namespace'::regclass AND n.nspname = 'public'
                ) THEN
                    RAISE EXCEPTION 'Control plane public schema must be empty';
                END IF;
                IF EXISTS (
                    SELECT FROM pg_catalog.pg_namespace n,
                        LATERAL pg_catalog.aclexplode(n.nspacl) a
                    WHERE n.nspname = 'public' AND a.grantee = 0 AND a.privilege_type = 'CREATE'
                ) THEN
                    RAISE EXCEPTION 'PUBLIC must not have CREATE on the public schema';
                END IF;
                IF EXISTS (
                    SELECT FROM pg_catalog.pg_namespace
                    WHERE nspname IN ('identity', 'provisioning') AND nspowner <> 'cp_owner'::regrole
                ) THEN
                    RAISE EXCEPTION 'Control plane schemas must be owned by cp_owner';
                END IF;
            END;
            $guard$;

            REVOKE ALL ON SCHEMA identity FROM PUBLIC;
            REVOKE ALL ON SCHEMA provisioning FROM PUBLIC;

            GRANT USAGE ON SCHEMA identity
                TO cp_runtime, cp_worker, cp_maintenance, cp_migrator,
                   flexcrm_archiver, flexcrm_replicator;
            GRANT USAGE ON SCHEMA provisioning
                TO cp_runtime, cp_worker, cp_maintenance, cp_migrator,
                   flexcrm_archiver, flexcrm_replicator;
        SQL);

        // =====================================================================
        // 1. Schema `identity` (Global Identity H1–H4)
        // =====================================================================

        // 1.1 identity.cp_identities (H3: CI partial unique email, NO UNIQUE on phone)
        $schema->create('identity.cp_identities', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('pg_catalog.uuidv7()'))->primary();
            $table->text('primary_email');
            $table->text('email_normalized')->storedAs('lower(btrim(primary_email))');
            $table->timestampTz('email_verified_at')->nullable();
            $table->text('phone')->nullable(); // H3: intentionally NO UNIQUE constraint
            $table->timestampTz('phone_verified_at')->nullable();
            $table->text('password_hash')->nullable(); // Argon2id
            $table->boolean('mfa_enabled')->default(false);
            $table->text('full_name');
            $table->text('default_locale')->default('ru');
            $table->text('status')->default('active');
            $table->bigInteger('profile_version')->default(1);
            $table->bigInteger('global_revocation_epoch')->default(1);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('deleted_at')->nullable();

            $table->index('phone', 'idx_cp_identities_phone_nonunique');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE identity.cp_identities
                ADD CONSTRAINT chk_cp_identities_nonempty
                    CHECK (btrim(primary_email) <> '' AND btrim(full_name) <> ''),
                ADD CONSTRAINT chk_cp_identities_status
                    CHECK (status IN ('active', 'locked', 'suspended', 'deleted')),
                ADD CONSTRAINT chk_cp_identities_versions
                    CHECK (profile_version >= 1 AND global_revocation_epoch >= 1);

            -- H3: Case-insensitive partial unique index on stored generated email_normalized
            CREATE UNIQUE INDEX uq_cp_identities_email_active
                ON identity.cp_identities (email_normalized)
                WHERE deleted_at IS NULL;
        SQL);

        // 1.2 identity.cp_identity_accounts (H1: sole cross-DB link key org_users.id === cp_identities.id)
        $schema->create('identity.cp_identity_accounts', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('pg_catalog.uuidv7()'))->primary();
            $table->uuid('identity_id');
            $table->uuid('account_id'); // Logical UUID to provisioning.cp_accounts.id (zero cross-schema FK per V3)
            $table->text('membership_status')->default('active');
            $table->boolean('is_owner')->default(false);
            $table->bigInteger('account_revocation_epoch')->default(1);
            $table->uuid('last_company_id')->nullable();
            $table->timestampTz('last_accessed_at')->nullable();
            $table->timestampTz('joined_at')->useCurrent();
            $table->timestampTz('removed_at')->nullable();

            $table->foreign('identity_id', 'fk_cp_identity_accounts_identity')
                ->references('id')->on('identity.cp_identities')
                ->restrictOnDelete();

            $table->unique(['identity_id', 'account_id'], 'uq_cp_identity_accounts_pair');
            $table->index(['identity_id', 'membership_status'], 'idx_cp_identity_accounts_by_identity');
            $table->index(['account_id', 'membership_status'], 'idx_cp_identity_accounts_by_account');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE identity.cp_identity_accounts
                ADD CONSTRAINT chk_cp_identity_accounts_status
                    CHECK (membership_status IN ('active', 'suspended', 'removed')),
                ADD CONSTRAINT chk_cp_identity_accounts_epoch
                    CHECK (account_revocation_epoch >= 1);
        SQL);

        // 1.3 identity.cp_idp_sessions
        $schema->create('identity.cp_idp_sessions', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('pg_catalog.uuidv7()'))->primary();
            $table->binary('session_token_hash')->unique('uq_cp_idp_sessions_token_hash');
            $table->uuid('identity_id');
            $table->uuid('active_account_id')->nullable();
            $table->uuid('active_company_id')->nullable();
            $table->bigInteger('issued_global_epoch');
            $table->uuid('device_id');
            $table->ipAddress('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->timestampTz('idle_expires_at');
            $table->timestampTz('absolute_expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('last_seen_at')->useCurrent();

            $table->foreign('identity_id', 'fk_cp_idp_sessions_identity')
                ->references('id')->on('identity.cp_identities')
                ->cascadeOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE identity.cp_idp_sessions
                ADD CONSTRAINT chk_cp_idp_sessions_hash_len
                    CHECK (octet_length(session_token_hash) = 32);

            CREATE INDEX idx_cp_idp_sessions_active_identity
                ON identity.cp_idp_sessions (identity_id)
                WHERE revoked_at IS NULL;
        SQL);

        // 1.4 identity.cp_oauth_clients
        $schema->create('identity.cp_oauth_clients', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('pg_catalog.uuidv7()'))->primary();
            $table->uuid('account_id')->nullable(); // Logical ref per V3
            $table->text('client_id')->unique('uq_cp_oauth_clients_client_id');
            $table->binary('client_secret_hash')->nullable();
            $table->text('name');
            $table->boolean('is_confidential')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE identity.cp_oauth_clients
                ADD COLUMN redirect_uris text[] NOT NULL DEFAULT ARRAY[]::text[],
                ADD COLUMN allowed_scopes text[] NOT NULL DEFAULT ARRAY[]::text[];
        SQL);

        // 1.5 identity.cp_refresh_tokens (OAuth 2.1 reuse detection via token_family_id)
        $schema->create('identity.cp_refresh_tokens', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('pg_catalog.uuidv7()'));
            $table->primary('id');
            $table->uuid('token_family_id');
            $table->binary('token_hash')->unique('uq_cp_refresh_tokens_hash');
            $table->uuid('session_id');
            $table->uuid('identity_id');
            $table->uuid('oauth_client_id');
            $table->uuid('device_id');
            $table->bigInteger('issued_global_epoch');
            $table->uuid('parent_token_id')->nullable();
            $table->timestampTz('rotated_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('session_id', 'fk_cp_refresh_tokens_session')
                ->references('id')->on('identity.cp_idp_sessions')->cascadeOnDelete();
            $table->foreign('identity_id', 'fk_cp_refresh_tokens_identity')
                ->references('id')->on('identity.cp_identities')->cascadeOnDelete();
            $table->foreign('oauth_client_id', 'fk_cp_refresh_tokens_client')
                ->references('id')->on('identity.cp_oauth_clients')->cascadeOnDelete();
            $table->foreign('parent_token_id', 'fk_cp_refresh_tokens_parent')
                ->references('id')->on('identity.cp_refresh_tokens')->nullOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE identity.cp_refresh_tokens
                ADD CONSTRAINT chk_cp_refresh_tokens_hash_len
                    CHECK (octet_length(token_hash) = 32);

            CREATE INDEX idx_cp_refresh_tokens_active_family
                ON identity.cp_refresh_tokens (token_family_id)
                WHERE revoked_at IS NULL;
        SQL);

        // 1.6 identity.cp_impersonation_grants (4-eyes + hard 4h TTL)
        $schema->create('identity.cp_impersonation_grants', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('pg_catalog.uuidv7()'))->primary();
            $table->uuid('support_identity_id');
            $table->uuid('target_identity_id');
            $table->uuid('target_account_id'); // Logical ref per V3
            $table->text('ticket_ref');
            $table->text('reason');
            $table->uuid('approved_by_identity_id');
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('support_identity_id', 'fk_cp_impersonation_support')
                ->references('id')->on('identity.cp_identities')->restrictOnDelete();
            $table->foreign('target_identity_id', 'fk_cp_impersonation_target')
                ->references('id')->on('identity.cp_identities')->restrictOnDelete();
            $table->foreign('approved_by_identity_id', 'fk_cp_impersonation_approver')
                ->references('id')->on('identity.cp_identities')->restrictOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE identity.cp_impersonation_grants
                ADD CONSTRAINT chk_cp_impersonation_4eyes
                    CHECK (support_identity_id <> approved_by_identity_id),
                ADD CONSTRAINT chk_cp_impersonation_max_4h
                    CHECK (expires_at > created_at AND expires_at <= created_at + interval '4 hours');
        SQL);

        // 1.7 identity.cp_revocation_epochs (Dual-Contour <=60s revocation)
        $schema->create('identity.cp_revocation_epochs', static function (Blueprint $table): void {
            $table->text('scope_type');
            $table->uuid('identity_id');
            $table->uuid('account_id'); // Zero-UUID for global_identity scope
            $table->bigInteger('epoch')->default(1);
            $table->text('reason');
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['scope_type', 'identity_id', 'account_id'], 'pk_cp_revocation_epochs');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE identity.cp_revocation_epochs
                ADD CONSTRAINT chk_cp_revocation_epochs_scope
                    CHECK (scope_type IN ('global_identity', 'account_member', 'account_all')),
                ADD CONSTRAINT chk_cp_revocation_epochs_val
                    CHECK (epoch >= 1);
        SQL);

        // =====================================================================
        // 2. Schema `provisioning` (Host Accounts, 12-State Saga #32 & Fleet Migrations)
        // Note: 8 upstream `tenant_pg_*` tables are installed via host wrapper
        // migration on `tenant_pg_catalog` (`search_path = provisioning`).
        // =====================================================================

        // 2.1 provisioning.cp_accounts
        $schema->create('provisioning.cp_accounts', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('pg_catalog.uuidv7()'))->primary();
            $table->text('slug');
            $table->text('signup_key')->unique('uq_cp_accounts_signup_key');
            $table->text('tenant_resource_ref')->unique('uq_cp_accounts_resource_ref');
            $table->uuid('owner_identity_id'); // Logical ref to identity.cp_identities.id (V3)
            $table->text('org_mode');
            $table->text('base_plan_version');
            $table->bigInteger('policy_epoch')->default(1);
            $table->boolean('is_sim_resource')->default(false); // 4-factor TestResourceGuard flag
            $table->text('status')->default('provisioning');
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('deleted_at')->nullable();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE provisioning.cp_accounts
                ADD CONSTRAINT chk_cp_accounts_slug
                    CHECK (slug ~ '^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$'),
                ADD CONSTRAINT chk_cp_accounts_org_mode
                    CHECK (org_mode IN ('single', 'holding')),
                ADD CONSTRAINT chk_cp_accounts_status
                    CHECK (status IN ('provisioning', 'active', 'suspended', 'migrating', 'archiving', 'deleted', 'failed')),
                ADD CONSTRAINT chk_cp_accounts_policy_epoch
                    CHECK (policy_epoch >= 1);

            CREATE UNIQUE INDEX uq_cp_accounts_slug_active
                ON provisioning.cp_accounts (slug)
                WHERE deleted_at IS NULL;
        SQL);

        // 2.2 provisioning.cp_domains
        $schema->create('provisioning.cp_domains', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('pg_catalog.uuidv7()'))->primary();
            $table->uuid('account_id');
            $table->text('hostname');
            $table->text('hostname_normalized')->storedAs('lower(btrim(hostname))');
            $table->text('kind');
            $table->boolean('is_primary')->default(false);
            $table->text('verification_token')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->text('tls_status')->default('pending');
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('account_id', 'fk_cp_domains_account')
                ->references('id')->on('provisioning.cp_accounts')->restrictOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE provisioning.cp_domains
                ADD CONSTRAINT chk_cp_domains_kind CHECK (kind IN ('subdomain', 'custom')),
                ADD CONSTRAINT chk_cp_domains_tls_status CHECK (tls_status IN ('pending', 'active', 'failed'));

            CREATE UNIQUE INDEX uq_cp_domains_hostname ON provisioning.cp_domains (hostname_normalized);
            CREATE UNIQUE INDEX uq_cp_domains_primary_per_account
                ON provisioning.cp_domains (account_id)
                WHERE is_primary = true;
        SQL);

        // 2.3 provisioning.cp_provisioning_sagas (12-state saga #32 + RFC 8785 JCS input_hash)
        $schema->create('provisioning.cp_provisioning_sagas', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('pg_catalog.uuidv7()'))->primary();
            $table->uuid('operation_id')->unique('uq_cp_sagas_operation_id');
            $table->text('signup_key')->unique('uq_cp_sagas_signup_key');
            $table->binary('input_hash'); // SHA-256 of RFC 8785 JCS canonical signup payload
            $table->jsonb('payload_json');
            $table->text('state')->default('RECEIVED');
            $table->smallInteger('attempt_count')->default(0);
            $table->smallInteger('max_attempts')->default(3);
            $table->uuid('account_id')->nullable();
            $table->text('resource_ref')->nullable();
            $table->uuid('cluster_id')->nullable();
            $table->integer('template_version')->nullable(); // Matches tenant_pg_templates.version
            $table->text('database_name')->nullable();
            $table->text('last_error_code')->nullable();
            $table->text('last_error_message')->nullable();
            $table->text('lease_owner')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->timestampTz('next_retry_at')->nullable();
            $table->timestampTz('alerted_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('completed_at')->nullable();

            $table->foreign('account_id', 'fk_cp_sagas_account')
                ->references('id')->on('provisioning.cp_accounts')->restrictOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE provisioning.cp_provisioning_sagas
                ADD CONSTRAINT chk_cp_sagas_input_hash_len
                    CHECK (octet_length(input_hash) = 32),
                ADD CONSTRAINT chk_cp_sagas_state
                    CHECK (state IN (
                        'RECEIVED', 'QUOTA_RESERVED', 'CLUSTER_SELECTED', 'DB_CLONING',
                        'POST_CLONE_HARDENED', 'SEEDED', 'VERIFIED', 'ACTIVATED',
                        'COMPLETED', 'RETRY_CLEANUP', 'COMPENSATING', 'FAILED_COMPENSATED'
                    )),
                ADD CONSTRAINT chk_cp_sagas_attempts
                    CHECK (attempt_count >= 0 AND max_attempts BETWEEN 1 AND 5 AND attempt_count <= max_attempts);

            -- Watchdog scan index (FOR UPDATE SKIP LOCKED, resume <= 15m)
            CREATE INDEX idx_cp_sagas_active_watchdog
                ON provisioning.cp_provisioning_sagas (lease_expires_at, next_retry_at)
                WHERE state NOT IN ('COMPLETED', 'FAILED_COMPENSATED');
        SQL);

        // 2.4 provisioning.cp_fleet_migrations (Expand/Backfill/Contract canary waves)
        $schema->create('provisioning.cp_fleet_migrations', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('pg_catalog.uuidv7()'))->primary();
            $table->text('release_tag')->unique('uq_cp_fleet_migrations_release_tag');
            $table->text('phase');
            $table->integer('template_version');
            $table->binary('target_schema_digest'); // 32-byte deterministic pg_catalog.sha256
            $table->text('status')->default('pending');
            $table->smallInteger('max_concurrency_cell')->default(4);
            $table->smallInteger('iops_budget_pct')->default(70);
            $table->integer('lock_timeout_ms')->default(2000);
            $table->jsonb('stats_json')->default(DB::raw("'{}'::jsonb"));
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('completed_at')->nullable();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE provisioning.cp_fleet_migrations
                ADD CONSTRAINT chk_cp_fleet_migrations_phase
                    CHECK (phase IN ('expand', 'backfill', 'contract')),
                ADD CONSTRAINT chk_cp_fleet_migrations_status
                    CHECK (status IN ('pending', 'canary_1', 'canary_10', 'rolling_100', 'paused', 'completed', 'aborted')),
                ADD CONSTRAINT chk_cp_fleet_migrations_digest_len
                    CHECK (octet_length(target_schema_digest) = 32),
                ADD CONSTRAINT chk_cp_fleet_migrations_concurrency
                    CHECK (max_concurrency_cell BETWEEN 1 AND 16),
                ADD CONSTRAINT chk_cp_fleet_migrations_iops
                    CHECK (iops_budget_pct BETWEEN 10 AND 95),
                ADD CONSTRAINT chk_cp_fleet_migrations_lock_timeout
                    CHECK (lock_timeout_ms BETWEEN 500 AND 10000);
        SQL);

        // 2.5 provisioning.cp_schema_states
        $schema->create('provisioning.cp_schema_states', static function (Blueprint $table): void {
            $table->uuid('account_id')->primary();
            $table->integer('current_template_version');
            $table->text('applied_release_tag');
            $table->string('last_incarnation', 128); // UUIDv7 string matching tenant-postgres
            $table->binary('schema_digest');
            $table->boolean('drift_detected')->default(false);
            $table->uuid('last_migration_id')->nullable();
            $table->text('status')->default('synced');
            $table->integer('lock_timeout_retries')->default(0);
            $table->timestampTz('last_migrated_at')->nullable();
            $table->timestampTz('last_verified_at')->nullable();

            $table->foreign('account_id', 'fk_cp_schema_states_account')
                ->references('id')->on('provisioning.cp_accounts')->cascadeOnDelete();
            $table->foreign('last_migration_id', 'fk_cp_schema_states_migration')
                ->references('id')->on('provisioning.cp_fleet_migrations')->nullOnDelete();

            $table->index(['applied_release_tag', 'status'], 'idx_cp_schema_states_release_status');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE provisioning.cp_schema_states
                ADD CONSTRAINT chk_cp_schema_states_digest_len CHECK (octet_length(schema_digest) = 32),
                ADD CONSTRAINT chk_cp_schema_states_status CHECK (status IN ('synced', 'migrating', 'failed', 'dormant_behind'));
        SQL);

        // 2.6 provisioning.cp_control_routes (Four-way recovery_generation fencing #29)
        $schema->create('provisioning.cp_control_routes', static function (Blueprint $table): void {
            $table->uuid('account_id')->primary();
            $table->uuid('cluster_id');
            $table->text('database_name');
            $table->string('incarnation', 128);
            $table->string('route_revision', 128);
            $table->string('recovery_generation', 128); // 32-hex cryptographic token
            $table->text('route_state')->default('provisioning');
            $table->text('pooler_dsn_ref');
            $table->text('direct_dsn_ref');
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('account_id', 'fk_cp_control_routes_account')
                ->references('id')->on('provisioning.cp_accounts')->restrictOnDelete();

            $table->unique(['cluster_id', 'database_name'], 'uq_cp_control_routes_cluster_db');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE provisioning.cp_control_routes
                ADD CONSTRAINT chk_cp_control_routes_dbname
                    CHECK (database_name ~ '^acc_[0-9a-f]{16,32}$'),
                ADD CONSTRAINT chk_cp_control_routes_state
                    CHECK (route_state IN ('provisioning', 'active', 'draining', 'frozen', 'cutover', 'fenced', 'archived'));
        SQL);

        // 2.7 provisioning.cp_ops_maintenance_jobs
        $schema->create('provisioning.cp_ops_maintenance_jobs', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('pg_catalog.uuidv7()'))->primary();
            $table->text('job_kind');
            $table->uuid('account_id')->nullable();
            $table->uuid('source_cluster_id')->nullable();
            $table->uuid('target_cluster_id')->nullable();
            $table->text('status')->default('queued');
            $table->string('idempotency_key', 96)->unique('uq_cp_ops_jobs_idempotency'); // RFC 8785 JCS
            $table->jsonb('payload_json')->default(DB::raw("'{}'::jsonb"));
            $table->text('lease_owner')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('account_id', 'fk_cp_ops_jobs_account')
                ->references('id')->on('provisioning.cp_accounts')->restrictOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE provisioning.cp_ops_maintenance_jobs
                ADD CONSTRAINT chk_cp_ops_jobs_kind
                    CHECK (job_kind IN ('cluster_move_dump', 'cluster_move_logical', 'template_rotate', 'pitr_fence_reopen', 'archive_offboard')),
                ADD CONSTRAINT chk_cp_ops_jobs_status
                    CHECK (status IN ('queued', 'running', 'completed', 'failed', 'aborted'));

            CREATE INDEX idx_cp_ops_jobs_active
                ON provisioning.cp_ops_maintenance_jobs (status, lease_expires_at)
                WHERE status IN ('queued', 'running');

            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA identity, provisioning
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA identity, provisioning
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
        SQL);

        $tables = <<<'SQL'
            identity.cp_identities,
            identity.cp_identity_accounts,
            identity.cp_idp_sessions,
            identity.cp_oauth_clients,
            identity.cp_refresh_tokens,
            identity.cp_impersonation_grants,
            identity.cp_revocation_epochs,
            provisioning.cp_accounts,
            provisioning.cp_domains,
            provisioning.cp_provisioning_sagas,
            provisioning.cp_fleet_migrations,
            provisioning.cp_schema_states,
            provisioning.cp_control_routes,
            provisioning.cp_ops_maintenance_jobs
            SQL;
        $db->unprepared(<<<SQL
            REVOKE ALL ON TABLE {$tables} FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE {$tables} TO cp_runtime, cp_worker;
            REVOKE TRUNCATE ON TABLE {$tables} FROM cp_runtime, cp_worker;
            GRANT SELECT ON TABLE {$tables} TO flexcrm_archiver, flexcrm_replicator;
            RESET ROLE;

            ALTER DEFAULT PRIVILEGES FOR ROLE cp_migrator IN SCHEMA identity, provisioning
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_migrator IN SCHEMA identity, provisioning
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    public function down(): void
    {
        $conn = $this->getConnection();
        MigrationDownGuard::assertAllowed($conn);

        $db = DB::connection($conn);
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            SET LOCAL ROLE cp_owner;

            DROP TABLE IF EXISTS provisioning.cp_ops_maintenance_jobs;
            DROP TABLE IF EXISTS provisioning.cp_control_routes;
            DROP TABLE IF EXISTS provisioning.cp_schema_states;
            DROP TABLE IF EXISTS provisioning.cp_fleet_migrations;
            DROP TABLE IF EXISTS provisioning.cp_provisioning_sagas;
            DROP TABLE IF EXISTS provisioning.cp_domains;
            DROP TABLE IF EXISTS provisioning.cp_accounts;

            DROP TABLE IF EXISTS identity.cp_revocation_epochs;
            DROP TABLE IF EXISTS identity.cp_impersonation_grants;
            DROP TABLE IF EXISTS identity.cp_refresh_tokens;
            DROP TABLE IF EXISTS identity.cp_oauth_clients;
            DROP TABLE IF EXISTS identity.cp_idp_sessions;
            DROP TABLE IF EXISTS identity.cp_identity_accounts;
            DROP TABLE IF EXISTS identity.cp_identities;
            RESET ROLE;
        SQL);
    }
};
