<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reference Laravel 13.44+ Migration (Tenant DB `acc_<hex>` — Schema `tasks`).
 *
 * Scope:
 *  - Tasks Engine (`tsk_projects`, `tsk_recurrence_rules`, `tsk_tasks` with Safety #3 `assignee_id`
 *    and Safety #4 UTC-isolated RRULE dedupe, `tsk_dependencies` with Safety #1 DAG guard).
 *  - Zero-DDL Strategy C Dynamic Processes (Safety #19 — ZERO `fld_ddl_ops`, ZERO `cst_<slug>`):
 *    `proc_field_schemas`, `proc_field_defs`, `proc_custom_entities`, `proc_entity_stages`,
 *    `proc_definitions`, `proc_versions` (immutability trigger), `proc_instances` (trigger-pinned
 *    `version_id` & `engine` Safety `#22`), `proc_records`, and 4 static typed projection tables
 *    `proc_idx_{text,num,ts,uuid}` with `AFTER DELETE` orphan cleanup triggers on both
 *    `tsk_tasks` and `proc_records`.
 *  - Unified `tasks.sys_wakeups` (`WakeupDriver`, 0 per-module crons per `I-6`) with canonical
 *    **36-type** `wakeup_type CHECK` covering ALL CRM / Tasks / Processes / Calendar / Attendance /
 *    Social (`soc.ack_reminder`) jobs + `sys_wakeups_lease_seq` (`CACHE 50`) + bounded `SECURITY DEFINER`
 *    `tasks.{claim_wakeup_batch_v1,renew_wakeup_lease_v1,complete_wakeup_v1}` operations (`L2-26`, `L4-33`).
 *  - Command-specific 4-policy Template A `ENABLE + FORCE ROW LEVEL SECURITY` with outer `::uuid[]`
 *    cast (`L2-01`, `L2-06`) on every table.
 *
 * @see plan/specs/ddl/03-crm-tasks-processes.md
 * @see plan/decisions/05-crm-tasks-processes.md (ADR-040..ADR-044)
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

            CREATE SCHEMA IF NOT EXISTS tasks AUTHORIZATION crm_core_owner;
            REVOKE ALL ON SCHEMA tasks FROM PUBLIC;
            GRANT USAGE ON SCHEMA tasks
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator,
                   org_tree_reader, flexcrm_archiver, flexcrm_replicator;

            CREATE SEQUENCE IF NOT EXISTS tasks.sys_wakeups_lease_seq
                AS bigint START WITH 1 INCREMENT BY 1 CACHE 50;
        SQL);

        // =====================================================================
        // 1. Zero-DDL Strategy C Field Schemas & Smart Process Entities
        // =====================================================================

        // 1.1 tasks.proc_field_schemas
        $schema->create('tasks.proc_field_schemas', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->string('owner_kind', 24);
            $table->string('code', 64);
            $table->string('name', 160);
            $table->integer('schema_version')->default(1);
            $table->boolean('is_locked')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'owner_kind', 'code'], 'uq_proc_field_schemas_code');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.proc_field_schemas
                ADD CONSTRAINT chk_proc_field_schemas_owner_kind
                    CHECK (owner_kind IN ('task_type', 'smart_process')),
                ADD CONSTRAINT chk_proc_field_schemas_version
                    CHECK (schema_version >= 1);
        SQL);

        // 1.2 tasks.proc_field_defs (14 strict field types, index/uniqueness guardrails)
        $schema->create('tasks.proc_field_defs', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('schema_id');
            $table->string('field_key', 64);
            $table->string('field_type', 24);
            $table->string('label', 160);
            $table->boolean('is_required')->default(false);
            $table->boolean('is_indexed')->default(false);
            $table->boolean('is_trgm_indexed')->default(false);
            $table->boolean('is_unique')->default(false);
            $table->string('index_state', 16)->default('none');
            $table->jsonb('default_value_json')->nullable();
            $table->jsonb('validation_rules')->default(DB::raw("'{}'::jsonb"));
            $table->jsonb('options_json')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('schema_id', 'fk_proc_field_defs_schema')
                ->references('id')->on('tasks.proc_field_schemas')->cascadeOnDelete();

            $table->unique(['company_id', 'schema_id', 'field_key'], 'uq_proc_field_defs_key');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.proc_field_defs
                ADD COLUMN required_on_statuses text[] NOT NULL DEFAULT ARRAY[]::text[],
                ADD CONSTRAINT chk_proc_field_defs_key
                    CHECK (field_key ~ '^[a-z][a-z0-9_]{1,62}$'),
                ADD CONSTRAINT chk_proc_field_defs_type
                    CHECK (field_type IN (
                        'string', 'text', 'integer', 'decimal', 'money_minor', 'boolean',
                        'date', 'timestamptz', 'enum', 'multi_enum',
                        'user_ref', 'dept_ref', 'entity_ref', 'file_ref'
                    )),
                ADD CONSTRAINT chk_proc_field_defs_index_state
                    CHECK (index_state IN ('none', 'backfilling', 'ready', 'dropping')),
                ADD CONSTRAINT chk_proc_field_defs_indexing_rules
                    CHECK (
                        (NOT is_unique OR is_indexed)
                        AND (NOT is_trgm_indexed OR (field_type = 'string' AND is_indexed))
                        AND (NOT is_indexed OR field_type <> 'text')
                        AND (NOT is_unique OR field_type NOT IN ('text', 'multi_enum', 'boolean', 'money_minor', 'dept_ref', 'file_ref'))
                    );
        SQL);

        // =====================================================================
        // 2. Versioned DAG Workflow Definitions, Versions & Pinned Instances (#22)
        // =====================================================================

        // 2.1 tasks.proc_definitions
        $schema->create('tasks.proc_definitions', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->string('slug', 64);
            $table->string('kind', 24);
            $table->string('name', 160);
            $table->string('trigger_event', 96)->nullable();
            $table->uuid('trigger_entity_scope_id')->nullable();
            $table->jsonb('trigger_filter_ast')->nullable(); // Bounded SafeExprAst (depth<=8, nodes<=64)
            $table->uuid('current_published_version_id')->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'slug'], 'uq_proc_definitions_slug');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.proc_definitions
                ADD CONSTRAINT chk_proc_definitions_kind
                    CHECK (kind IN ('task_approval', 'dag_workflow', 'smart_process'));
        SQL);

        // 2.2 tasks.proc_versions (published/retired graphs immutable via trigger)
        $schema->create('tasks.proc_versions', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('definition_id');
            $table->integer('version_no');
            $table->string('status', 16)->default('draft');
            $table->string('engine', 16)->default('db_dag');
            $table->jsonb('graph_json');
            $table->string('graph_hash', 96); // RFC 8785 JCS SHA-256
            $table->string('validation_digest', 96); // GraphValidator 10-rule digest (#20)
            $table->smallInteger('max_rework_rounds')->default(10);
            $table->uuid('published_by')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('definition_id', 'fk_proc_versions_definition')
                ->references('id')->on('tasks.proc_definitions')->restrictOnDelete();

            $table->unique(['company_id', 'definition_id', 'version_no'], 'uq_proc_versions_no');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.proc_versions
                ADD CONSTRAINT chk_proc_versions_no CHECK (version_no >= 1),
                ADD CONSTRAINT chk_proc_versions_status CHECK (status IN ('draft', 'published', 'retired')),
                ADD CONSTRAINT chk_proc_versions_engine CHECK (engine IN ('db_dag', 'temporal')),
                ADD CONSTRAINT chk_proc_versions_rework CHECK (max_rework_rounds BETWEEN 1 AND 25);

            CREATE UNIQUE INDEX uq_proc_versions_single_published
                ON tasks.proc_versions (company_id, definition_id)
                WHERE status = 'published';

            ALTER TABLE tasks.proc_definitions
                ADD CONSTRAINT fk_proc_definitions_published_version
                    FOREIGN KEY (current_published_version_id)
                    REFERENCES tasks.proc_versions (id)
                    ON DELETE RESTRICT;
        SQL);

        // 2.3 tasks.proc_instances (trigger-pinned version_id & engine — Safety #22)
        $schema->create('tasks.proc_instances', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('definition_id');
            $table->uuid('version_id'); // IMMUTABLE after INSERT (trg_proc_instances_pin_version #22)
            $table->string('engine', 16)->default('db_dag'); // IMMUTABLE after INSERT (#22)
            $table->string('external_workflow_id', 160)->nullable();
            $table->string('external_run_id', 160)->nullable();
            $table->string('status', 24)->default('running');
            $table->string('subject_type', 32);
            $table->uuid('subject_id');
            $table->uuid('initiator_id');
            $table->uuid('initiator_dept_id')->nullable();
            $table->smallInteger('current_round_no')->default(1);
            $table->smallInteger('causation_depth')->default(0);
            $table->uuid('parent_instance_id')->nullable();
            $table->jsonb('context_json')->default(DB::raw("'{}'::jsonb"));
            $table->integer('version')->default(1);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('completed_at')->nullable();

            $table->foreign('definition_id', 'fk_proc_instances_definition')
                ->references('id')->on('tasks.proc_definitions')->restrictOnDelete();
            $table->foreign('version_id', 'fk_proc_instances_version')
                ->references('id')->on('tasks.proc_versions')->restrictOnDelete();
            $table->foreign('parent_instance_id', 'fk_proc_instances_parent')
                ->references('id')->on('tasks.proc_instances')->restrictOnDelete();

            $table->index(['company_id', 'subject_type', 'subject_id'], 'idx_proc_instances_subject');
            $table->index(['company_id', 'status', 'updated_at'], 'idx_proc_instances_status');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.proc_instances
                ADD CONSTRAINT chk_proc_instances_engine
                    CHECK (engine IN ('db_dag', 'temporal')),
                ADD CONSTRAINT chk_proc_instances_status
                    CHECK (status IN ('running', 'waiting_approval', 'waiting_event', 'completed', 'rejected', 'failed', 'cancelled')),
                ADD CONSTRAINT chk_proc_instances_round
                    CHECK (current_round_no >= 1),
                ADD CONSTRAINT chk_proc_instances_causation
                    CHECK (causation_depth BETWEEN 0 AND 5);

            -- Safety #22: Pin running instance version_id & engine immutably
            CREATE OR REPLACE FUNCTION tasks.trg_proc_instances_pin_version()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF NEW.version_id IS DISTINCT FROM OLD.version_id
                   OR NEW.engine IS DISTINCT FROM OLD.engine
                THEN
                    RAISE EXCEPTION 'proc_instances.version_id and engine are permanently pinned after creation (Safety #22)'
                        USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER trg_proc_instances_pin_version
                BEFORE UPDATE ON tasks.proc_instances
                FOR EACH ROW
                EXECUTE FUNCTION tasks.trg_proc_instances_pin_version();

            CREATE OR REPLACE FUNCTION tasks.trg_proc_versions_immutable()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF OLD.status IN ('published', 'retired')
                   AND (
                       NEW.graph_json IS DISTINCT FROM OLD.graph_json
                       OR NEW.graph_hash IS DISTINCT FROM OLD.graph_hash
                       OR NEW.engine IS DISTINCT FROM OLD.engine
                   )
                THEN
                    RAISE EXCEPTION 'Published/retired proc_versions graph is immutable'
                        USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER trg_proc_versions_immutable
                BEFORE UPDATE ON tasks.proc_versions
                FOR EACH ROW
                EXECUTE FUNCTION tasks.trg_proc_versions_immutable();
        SQL);

        // 2.4 Smart Process Entities, Stages & Canonical JSONB Records (`proc_records`)
        $schema->create('tasks.proc_custom_entities', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->string('slug', 64);
            $table->string('name', 160);
            $table->string('plural_name', 160);
            $table->string('icon', 64)->nullable();
            $table->uuid('field_schema_id');
            $table->uuid('default_proc_def_id')->nullable();
            $table->string('source', 16)->default('custom');
            $table->string('vertical_key', 64)->nullable();
            $table->boolean('allow_kanban')->default(true);
            $table->boolean('is_lockable')->default(false);
            $table->boolean('is_archived')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('field_schema_id', 'fk_proc_custom_entities_schema')
                ->references('id')->on('tasks.proc_field_schemas')->restrictOnDelete();
            $table->foreign('default_proc_def_id', 'fk_proc_custom_entities_def')
                ->references('id')->on('tasks.proc_definitions')->nullOnDelete();

            $table->unique(['company_id', 'slug'], 'uq_proc_custom_entities_slug');
        });

        $schema->create('tasks.proc_entity_stages', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('entity_def_id');
            $table->string('slug', 64);
            $table->string('name', 160);
            $table->string('stage_kind', 16)->default('active');
            $table->integer('sort_order')->default(0);
            $table->uuid('on_enter_proc_def_id')->nullable();

            $table->foreign('entity_def_id', 'fk_proc_entity_stages_def')
                ->references('id')->on('tasks.proc_custom_entities')->cascadeOnDelete();
            $table->foreign('on_enter_proc_def_id', 'fk_proc_entity_stages_proc')
                ->references('id')->on('tasks.proc_definitions')->nullOnDelete();

            $table->unique(['company_id', 'entity_def_id', 'slug'], 'uq_proc_entity_stages_slug');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.proc_custom_entities
                ADD CONSTRAINT chk_proc_custom_entities_source CHECK (source IN ('custom', 'vertical'));
            ALTER TABLE tasks.proc_entity_stages
                ADD COLUMN required_field_keys text[] NOT NULL DEFAULT ARRAY[]::text[],
                ADD COLUMN allowed_next_stage_ids uuid[] NULL,
                ADD CONSTRAINT chk_proc_entity_stages_kind
                    CHECK (stage_kind IN ('initial', 'active', 'won', 'lost', 'cancelled'));
        SQL);

        // 2.5 tasks.proc_records (Zero-DDL Strategy C canonical JSONB Smart Process records)
        $schema->create('tasks.proc_records', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('entity_def_id');
            $table->uuid('stage_id');
            $table->string('title', 320);
            $table->uuid('owner_id');
            $table->uuid('department_id')->nullable();
            $table->uuid('active_proc_inst_id')->nullable();
            $table->jsonb('data')->default(DB::raw("'{}'::jsonb"));
            $table->boolean('is_locked')->default(false);
            $table->integer('version')->default(1);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('archived_at')->nullable();

            $table->foreign('entity_def_id', 'fk_proc_records_entity_def')
                ->references('id')->on('tasks.proc_custom_entities')->restrictOnDelete();
            $table->foreign('stage_id', 'fk_proc_records_stage')
                ->references('id')->on('tasks.proc_entity_stages')->restrictOnDelete();
            $table->foreign('active_proc_inst_id', 'fk_proc_records_active_proc')
                ->references('id')->on('tasks.proc_instances')->nullOnDelete();
        });

        $db->unprepared(<<<'SQL'
            CREATE INDEX idx_proc_records_active_cover
                ON tasks.proc_records (company_id, entity_def_id, id)
                INCLUDE (stage_id)
                WHERE archived_at IS NULL;
        SQL);

        // =====================================================================
        // 3. Core Tasks (`tsk_projects`, `tsk_recurrence_rules`, `tsk_tasks`, `tsk_dependencies`)
        // =====================================================================

        $schema->create('tasks.tsk_projects', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->string('code', 16);
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->uuid('owner_id');
            $table->uuid('department_id')->nullable();
            $table->uuid('group_id')->nullable(); // Logical ref to social.sck_groups (V3)
            $table->boolean('auto_schedule_dag')->default(false);
            $table->string('status', 16)->default('active');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'code'], 'uq_tsk_projects_code');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_projects
                ADD CONSTRAINT chk_tsk_projects_code CHECK (code ~ '^[A-Z0-9_-]{2,16}$'),
                ADD CONSTRAINT chk_tsk_projects_status CHECK (status IN ('active', 'archived'));
        SQL);

        $schema->create('tasks.tsk_recurrence_rules', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('project_id');
            $table->text('rfc5545_rrule'); // Floating rule (NO Z / TZID — UTC-isolated Safety #4)
            $table->string('tz_name', 64)->default('Europe/Moscow');
            $table->time('wall_time');
            $table->date('anchor_local_date');
            $table->date('until_local_date')->nullable();
            $table->date('materialized_until')->nullable();
            $table->string('catchup_policy', 16)->default('skip_missed');
            $table->string('status', 16)->default('active');
            $table->integer('rule_version')->default(1);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('project_id', 'fk_tsk_recurrence_project')
                ->references('id')->on('tasks.tsk_projects')->cascadeOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_recurrence_rules
                ADD CONSTRAINT chk_tsk_recurrence_catchup CHECK (catchup_policy IN ('skip_missed', 'create_latest')),
                ADD CONSTRAINT chk_tsk_recurrence_status CHECK (status IN ('active', 'paused', 'completed'));
        SQL);

        // 3.3 tasks.tsk_tasks
        $schema->create('tasks.tsk_tasks', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('project_id');
            $table->uuid('parent_task_id')->nullable();
            $table->uuid('proc_instance_id')->nullable();
            $table->uuid('recurrence_rule_id')->nullable();
            $table->string('occurrence_key', 32)->nullable();
            $table->boolean('recurrence_detached')->default(false);
            $table->string('title', 320);
            $table->text('description')->nullable();
            $table->string('status', 16)->default('open');
            $table->smallInteger('priority')->default(2);
            $table->boolean('requires_acceptance')->default(false);
            $table->uuid('author_id');
            $table->uuid('assignee_id'); // Safety #3: sole principal for submit/complete/KPI
            $table->uuid('department_id')->nullable();
            $table->jsonb('custom_data')->default(DB::raw("'{}'::jsonb"));
            $table->timestampTz('planned_start_at')->nullable();
            $table->timestampTz('due_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->integer('estimated_minutes')->default(0);
            $table->integer('rework_count')->default(0);
            $table->boolean('needs_reassignment')->default(false);
            $table->integer('version')->default(1);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('archived_at')->nullable();

            $table->foreign('project_id', 'fk_tsk_tasks_project')
                ->references('id')->on('tasks.tsk_projects')->restrictOnDelete();
            $table->foreign('parent_task_id', 'fk_tsk_tasks_parent')
                ->references('id')->on('tasks.tsk_tasks')->nullOnDelete();
            $table->foreign('proc_instance_id', 'fk_tsk_tasks_proc_instance')
                ->references('id')->on('tasks.proc_instances')->nullOnDelete();
            $table->foreign('recurrence_rule_id', 'fk_tsk_tasks_recurrence')
                ->references('id')->on('tasks.tsk_recurrence_rules')->nullOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_tasks
                ADD CONSTRAINT chk_tsk_tasks_status
                    CHECK (status IN ('open', 'in_progress', 'waiting', 'review', 'done', 'cancelled')),
                ADD CONSTRAINT chk_tsk_tasks_nonneg
                    CHECK (estimated_minutes >= 0 AND rework_count >= 0),
                ADD CONSTRAINT chk_tsk_tasks_no_self_parent
                    CHECK (parent_task_id IS NULL OR parent_task_id <> id);

            -- Safety #4: PG 19 ON CONFLICT DO SELECT deduplication target
            CREATE UNIQUE INDEX uq_tsk_tasks_recurrence_occurrence
                ON tasks.tsk_tasks (company_id, recurrence_rule_id, occurrence_key)
                WHERE recurrence_rule_id IS NOT NULL;

            CREATE INDEX idx_tsk_tasks_assignee_due
                ON tasks.tsk_tasks (company_id, assignee_id, status, COALESCE(due_at, '-infinity'::timestamptz) DESC, id DESC);
        SQL);

        // 3.4 tasks.tsk_dependencies (Safety #1: serialized pg_advisory_xact_lock + PG 19 WITH RECURSIVE ... CYCLE)
        $schema->create('tasks.tsk_dependencies', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('project_id');
            $table->uuid('predecessor_task_id');
            $table->uuid('successor_task_id');
            $table->string('dependency_type', 4)->default('FS');
            $table->integer('lag_minutes')->default(0);
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('project_id', 'fk_tsk_deps_project')
                ->references('id')->on('tasks.tsk_projects')->cascadeOnDelete();
            $table->foreign('predecessor_task_id', 'fk_tsk_deps_predecessor')
                ->references('id')->on('tasks.tsk_tasks')->cascadeOnDelete();
            $table->foreign('successor_task_id', 'fk_tsk_deps_successor')
                ->references('id')->on('tasks.tsk_tasks')->cascadeOnDelete();

            $table->unique(['company_id', 'predecessor_task_id', 'successor_task_id'], 'uq_tsk_deps_edge');
            $table->index(['company_id', 'project_id', 'successor_task_id'], 'idx_tsk_deps_successor');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.tsk_dependencies
                ADD CONSTRAINT chk_tsk_deps_type CHECK (dependency_type IN ('FS', 'SS', 'FF', 'SF')),
                ADD CONSTRAINT chk_tsk_deps_no_self CHECK (predecessor_task_id <> successor_task_id);
        SQL);

        // =====================================================================
        // 4. Zero-DDL Strategy C: 4 Static Typed Index Projection Tables
        //    `proc_idx_{text,num,ts,uuid}` + AFTER DELETE Orphan Cleanup Triggers
        // =====================================================================
        $db->unprepared(<<<'SQL'
            CREATE TABLE tasks.proc_idx_text (
                company_id      uuid        NOT NULL,
                owner_kind      varchar(16) NOT NULL,
                owner_id        uuid        NOT NULL,
                field_id        uuid        NOT NULL REFERENCES tasks.proc_field_defs (id) ON DELETE CASCADE,
                value_ord       smallint    NOT NULL DEFAULT 0,
                scope_id        uuid        NOT NULL,
                val_norm        text        NOT NULL,
                is_unique       boolean     NOT NULL DEFAULT false,
                is_trgm_indexed boolean     NOT NULL DEFAULT false,
                PRIMARY KEY (company_id, owner_kind, owner_id, field_id, value_ord),
                CONSTRAINT chk_proc_idx_text_owner CHECK (owner_kind IN ('task', 'sp_record')),
                CONSTRAINT chk_proc_idx_text_ord   CHECK (value_ord >= 0),
                CONSTRAINT chk_proc_idx_text_len   CHECK (char_length(val_norm) <= 255)
            );

            CREATE INDEX idx_proc_idx_text_prefix
                ON tasks.proc_idx_text (company_id, owner_kind, scope_id, field_id, val_norm text_pattern_ops, owner_id DESC);
            CREATE UNIQUE INDEX uq_proc_idx_text_unique
                ON tasks.proc_idx_text (company_id, owner_kind, scope_id, field_id, val_norm)
                WHERE is_unique = true;
            CREATE INDEX idx_proc_idx_text_trgm
                ON tasks.proc_idx_text USING gin (val_norm ext.gin_trgm_ops)
                WHERE is_trgm_indexed = true;

            CREATE TABLE tasks.proc_idx_num (
                company_id uuid          NOT NULL,
                owner_kind varchar(16)   NOT NULL,
                owner_id   uuid          NOT NULL,
                field_id   uuid          NOT NULL REFERENCES tasks.proc_field_defs (id) ON DELETE CASCADE,
                scope_id   uuid          NOT NULL,
                val_num    numeric(24,4) NOT NULL,
                val_meta   text          NULL,
                is_unique  boolean       NOT NULL DEFAULT false,
                PRIMARY KEY (company_id, owner_kind, owner_id, field_id),
                CONSTRAINT chk_proc_idx_num_owner CHECK (owner_kind IN ('task', 'sp_record'))
            );

            CREATE INDEX idx_proc_idx_num_range
                ON tasks.proc_idx_num (company_id, owner_kind, scope_id, field_id, val_num DESC, owner_id DESC);
            CREATE UNIQUE INDEX uq_proc_idx_num_unique
                ON tasks.proc_idx_num (company_id, owner_kind, scope_id, field_id, val_num)
                WHERE is_unique = true;

            CREATE TABLE tasks.proc_idx_ts (
                company_id uuid        NOT NULL,
                owner_kind varchar(16) NOT NULL,
                owner_id   uuid        NOT NULL,
                field_id   uuid        NOT NULL REFERENCES tasks.proc_field_defs (id) ON DELETE CASCADE,
                scope_id   uuid        NOT NULL,
                val_ts     timestamptz NOT NULL,
                is_unique  boolean     NOT NULL DEFAULT false,
                PRIMARY KEY (company_id, owner_kind, owner_id, field_id),
                CONSTRAINT chk_proc_idx_ts_owner CHECK (owner_kind IN ('task', 'sp_record'))
            );

            CREATE INDEX idx_proc_idx_ts_range
                ON tasks.proc_idx_ts (company_id, owner_kind, scope_id, field_id, val_ts DESC, owner_id DESC);
            CREATE UNIQUE INDEX uq_proc_idx_ts_unique
                ON tasks.proc_idx_ts (company_id, owner_kind, scope_id, field_id, val_ts)
                WHERE is_unique = true;

            CREATE TABLE tasks.proc_idx_uuid (
                company_id uuid        NOT NULL,
                owner_kind varchar(16) NOT NULL,
                owner_id   uuid        NOT NULL,
                field_id   uuid        NOT NULL REFERENCES tasks.proc_field_defs (id) ON DELETE CASCADE,
                value_ord  smallint    NOT NULL DEFAULT 0,
                scope_id   uuid        NOT NULL,
                val_uuid   uuid        NOT NULL,
                val_kind   text        NOT NULL DEFAULT '',
                is_unique  boolean     NOT NULL DEFAULT false,
                PRIMARY KEY (company_id, owner_kind, owner_id, field_id, value_ord),
                CONSTRAINT chk_proc_idx_uuid_owner CHECK (owner_kind IN ('task', 'sp_record')),
                CONSTRAINT chk_proc_idx_uuid_ord   CHECK (value_ord BETWEEN 0 AND 19)
            );

            CREATE INDEX idx_proc_idx_uuid_lookup
                ON tasks.proc_idx_uuid (company_id, owner_kind, scope_id, field_id, val_uuid, owner_id DESC);
            CREATE UNIQUE INDEX uq_proc_idx_uuid_unique
                ON tasks.proc_idx_uuid (company_id, owner_kind, scope_id, field_id, val_kind, val_uuid)
                WHERE is_unique = true;

            -- AFTER DELETE orphan cleanup trigger function for Strategy C projections (152-FZ / physical purge)
            CREATE OR REPLACE FUNCTION tasks.trg_purge_proc_idx_orphans()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_owner_kind text := TG_ARGV[0];
            BEGIN
                DELETE FROM tasks.proc_idx_text
                 WHERE company_id = OLD.company_id AND owner_kind = v_owner_kind AND owner_id = OLD.id;
                DELETE FROM tasks.proc_idx_num
                 WHERE company_id = OLD.company_id AND owner_kind = v_owner_kind AND owner_id = OLD.id;
                DELETE FROM tasks.proc_idx_ts
                 WHERE company_id = OLD.company_id AND owner_kind = v_owner_kind AND owner_id = OLD.id;
                DELETE FROM tasks.proc_idx_uuid
                 WHERE company_id = OLD.company_id AND owner_kind = v_owner_kind AND owner_id = OLD.id;
                RETURN OLD;
            END;
            $$;

            CREATE TRIGGER trg_tsk_tasks_purge_proc_idx
                AFTER DELETE ON tasks.tsk_tasks
                FOR EACH ROW
                EXECUTE FUNCTION tasks.trg_purge_proc_idx_orphans('task');

            CREATE TRIGGER trg_proc_records_purge_proc_idx
                AFTER DELETE ON tasks.proc_records
                FOR EACH ROW
                EXECUTE FUNCTION tasks.trg_purge_proc_idx_orphans('sp_record');
        SQL);

        // =====================================================================
        // 5. Unified Platform `WakeupDriver` (`tasks.sys_wakeups`)
        //    Expanded CHECK covering ALL CRM / Tasks / Processes / Cal / Att jobs
        // =====================================================================
        $schema->create('tasks.sys_wakeups', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->text('wakeup_type');
            $table->text('dedupe_key');
            $table->string('entity_type', 32)->nullable();
            $table->uuid('entity_id')->nullable();
            $table->timestampTz('due_at');
            $table->timestampTz('available_at'); // = due_at when pending; = lease_expires_at when leased
            $table->jsonb('payload_json')->default(DB::raw("'{}'::jsonb"));
            $table->string('status', 16)->default('pending');
            $table->text('lease_owner')->nullable();
            $table->bigInteger('lease_token')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->smallInteger('attempts')->default(0);
            $table->smallInteger('max_attempts')->default(10);
            $table->text('last_error')->nullable();
            $table->timestampTz('dead_lettered_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('completed_at')->nullable();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE tasks.sys_wakeups
                ADD CONSTRAINT chk_sys_wakeups_status
                    CHECK (status IN ('pending', 'leased', 'done', 'cancelled', 'obsolete', 'dead_letter')),
                ADD CONSTRAINT chk_sys_wakeups_attempts
                    CHECK (attempts >= 0 AND max_attempts BETWEEN 1 AND 50),
                ADD CONSTRAINT chk_sys_wakeups_type
                    CHECK (wakeup_type IN (
                        -- CRM
                        'crm.rotten_check',
                        'crm.request_sla',
                        'crm.timeline_partition_ensure',
                        'crm.relations_integrity_sweep',
                        'crm.analytics_rollup',
                        'crm.forecast_eod',
                        'crm.quota_reconcile',
                        'crm.health_override_expire',
                        'crm.account_health_recalc',
                        -- Tasks
                        'tsk.recurrence_materialize',
                        'tsk.due_reminder',
                        'tsk.overdue_check',
                        'tsk.overdue_escalation',
                        'tsk.timer_autocap',
                        'tsk.kpi_reconcile',
                        -- Dynamic Processes & Strategy C
                        'wfl.step_resume',
                        'wfl.timer_fire',
                        'wfl.approval_sla',
                        'wfl.approval_escalate',
                        'wfl.incident_retry',
                        'wfl.deactivated_reroute',
                        'proc.idx_backfill',
                        'proc.idx_drop',
                        -- Corporate Calendar (Wave 1.5)
                        'cal.reminder.fire',
                        'cal.horizon.extend',
                        'cal.resource_booking.expire_hold',
                        'cal.booking_hold.expire',
                        'cal.sync.pull',
                        'cal.sync.push',
                        'cal.sync.secret_rotation_audit',
                        -- RU Time & Attendance (Wave 1.5)
                        'att.day.auto_close',
                        'att.day.planned_stop',
                        'att.timesheet.nightly_recalc',
                        'att.timesheet.reminder',
                        'att.compliance.purge_raw_geo',
                        -- Social / Company Feed (L2-26 / L4-33: exact 36th canonical wakeup type)
                        'soc.ack_reminder'
                    ));

            CREATE UNIQUE INDEX uq_sys_wakeups_active_dedupe
                ON tasks.sys_wakeups (company_id, wakeup_type, dedupe_key)
                WHERE status IN ('pending', 'leased');

            -- Fair per-type LATERAL SKIP LOCKED claiming index (zero WindowAgg starvation)
            CREATE INDEX idx_sys_wakeups_fair_claim
                ON tasks.sys_wakeups (wakeup_type, available_at ASC, id ASC)
                WHERE status IN ('pending', 'leased');

            -- =================================================================
            -- 5.2 L2-26 & R2-43: Bounded SECURITY DEFINER Worker Operations on sys_wakeups
            --     Replaces unconditional `FOR ALL` worker policy (0 unrestricted cross-company INSERT/DELETE).
            --     Narrow grants for `org_tree_reader` (L2-37): SELECT/UPDATE on sys_wakeups + sequence ONLY.
            -- =================================================================
            GRANT SELECT, UPDATE ON tasks.sys_wakeups TO org_tree_reader;
            GRANT USAGE, SELECT ON SEQUENCE tasks.sys_wakeups_lease_seq TO org_tree_reader;
        SQL);

        $bootstrapDb->unprepared(<<<'SQL'
            -- Privileged DBA bootstrap step (flexcrm_bootstrap_admin): install org_tree_reader-owned
            -- bounded wakeup SECURITY DEFINER operations (L2-02, L2-26, R2-43).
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

            GRANT CREATE ON SCHEMA tasks TO org_tree_reader;
            SET LOCAL ROLE org_tree_reader;

            CREATE OR REPLACE FUNCTION tasks.claim_wakeup_batch_v1(
                p_worker_id text,
                p_wakeup_types text[] DEFAULT NULL,
                p_batch_limit int DEFAULT 20,
                p_lease_seconds int DEFAULT 60
            ) RETURNS SETOF tasks.sys_wakeups
            LANGUAGE plpgsql
            VOLATILE
            SECURITY DEFINER
            SET search_path = pg_catalog, tasks, pg_temp
            AS $$
            DECLARE
                v_limit     int := LEAST(GREATEST(COALESCE(p_batch_limit, 20), 1), 100);
                v_lease_sec int := LEAST(GREATEST(COALESCE(p_lease_seconds, 60), 5), 600);
                v_now       timestamptz := now();
                v_until     timestamptz := v_now + make_interval(secs => v_lease_sec);
            BEGIN
                IF p_worker_id IS NULL OR btrim(p_worker_id) = '' THEN
                    RAISE EXCEPTION 'wakeup_worker_id_required' USING ERRCODE = '22023';
                END IF;

                -- R2-43: FIRST atomically reap expired leased rows that exhausted max_attempts
                -- (worker crash on final attempt) into 'dead_letter' BEFORE claiming eligible rows!
                WITH exhausted AS (
                    SELECT w.id
                      FROM tasks.sys_wakeups w
                     WHERE w.status = 'leased'
                       AND w.lease_expires_at <= v_now
                       AND w.attempts >= w.max_attempts
                       AND (p_wakeup_types IS NULL OR w.wakeup_type = ANY(p_wakeup_types))
                     ORDER BY w.lease_expires_at ASC, w.id ASC
                     LIMIT v_limit
                     FOR UPDATE SKIP LOCKED
                )
                UPDATE tasks.sys_wakeups w
                   SET status           = 'dead_letter',
                       dead_lettered_at = v_now,
                       lease_owner      = NULL,
                       lease_token      = NULL,
                       lease_expires_at = NULL,
                       last_error       = COALESCE(w.last_error, 'worker_crash_on_final_attempt'),
                       updated_at       = v_now
                  FROM exhausted e
                 WHERE w.id = e.id;

                RETURN QUERY
                WITH active_types AS (
                    SELECT DISTINCT w.wakeup_type
                      FROM tasks.sys_wakeups w
                     WHERE (
                               (w.status = 'pending' AND w.available_at <= v_now)
                               OR (w.status = 'leased' AND w.lease_expires_at <= v_now)
                           )
                       AND w.attempts < w.max_attempts
                       AND (p_wakeup_types IS NULL OR w.wakeup_type = ANY(p_wakeup_types))
                ),
                candidates AS (
                    SELECT picked.id
                      FROM active_types t
                      CROSS JOIN LATERAL (
                          SELECT w.id
                            FROM tasks.sys_wakeups w
                           WHERE w.wakeup_type = t.wakeup_type
                             AND (
                                     (w.status = 'pending' AND w.available_at <= v_now)
                                     OR (w.status = 'leased' AND w.lease_expires_at <= v_now)
                                 )
                             AND w.attempts < w.max_attempts
                           ORDER BY w.available_at ASC, w.id ASC
                           LIMIT GREATEST(1, v_limit / GREATEST(1, (SELECT count(*) FROM active_types))::int)
                           FOR UPDATE SKIP LOCKED
                      ) picked
                     LIMIT v_limit
                )
                UPDATE tasks.sys_wakeups w
                   SET status           = 'leased',
                       lease_owner      = p_worker_id,
                       lease_token      = nextval('tasks.sys_wakeups_lease_seq'),
                       lease_expires_at = v_until,
                       available_at     = v_until,
                       attempts         = w.attempts + 1,
                       updated_at       = v_now
                  FROM candidates c
                 WHERE w.id = c.id
                RETURNING w.*;
            END;
            $$;

            CREATE OR REPLACE FUNCTION tasks.renew_wakeup_lease_v1(
                p_wakeup_id uuid,
                p_worker_id text,
                p_lease_token bigint,
                p_lease_seconds int DEFAULT 60
            ) RETURNS boolean
            LANGUAGE plpgsql
            VOLATILE
            SECURITY DEFINER
            SET search_path = pg_catalog, tasks, pg_temp
            AS $$
            DECLARE
                v_lease_sec int := LEAST(GREATEST(COALESCE(p_lease_seconds, 60), 5), 600);
                v_now       timestamptz := now();
                v_until     timestamptz := v_now + make_interval(secs => v_lease_sec);
            BEGIN
                UPDATE tasks.sys_wakeups
                   SET lease_expires_at = v_until,
                       available_at     = v_until,
                       updated_at       = v_now
                 WHERE id = p_wakeup_id
                   AND status = 'leased'
                   AND lease_owner = p_worker_id
                   AND lease_token = p_lease_token;

                RETURN FOUND;
            END;
            $$;

            CREATE OR REPLACE FUNCTION tasks.complete_wakeup_v1(
                p_wakeup_id uuid,
                p_worker_id text,
                p_lease_token bigint,
                p_outcome text,
                p_next_available_at timestamptz DEFAULT NULL,
                p_last_error text DEFAULT NULL
            ) RETURNS boolean
            LANGUAGE plpgsql
            VOLATILE
            SECURITY DEFINER
            SET search_path = pg_catalog, tasks, pg_temp
            AS $$
            DECLARE
                v_now timestamptz := now();
            BEGIN
                IF p_outcome NOT IN ('done', 'retry', 'obsolete', 'dead_letter') THEN
                    RAISE EXCEPTION 'wakeup_invalid_outcome: %', p_outcome USING ERRCODE = '22023';
                END IF;

                IF p_outcome = 'done' THEN
                    UPDATE tasks.sys_wakeups
                       SET status           = 'done',
                           completed_at     = v_now,
                           lease_owner      = NULL,
                           lease_token      = NULL,
                           lease_expires_at = NULL,
                           last_error       = NULL,
                           updated_at       = v_now
                     WHERE id = p_wakeup_id
                       AND status = 'leased'
                       AND lease_owner = p_worker_id
                       AND lease_token = p_lease_token;
                ELSIF p_outcome = 'retry' THEN
                    UPDATE tasks.sys_wakeups
                       SET status           = CASE WHEN attempts >= max_attempts THEN 'dead_letter' ELSE 'pending' END,
                           dead_lettered_at = CASE WHEN attempts >= max_attempts THEN v_now ELSE dead_lettered_at END,
                           available_at     = CASE WHEN attempts >= max_attempts THEN v_now
                                                   ELSE COALESCE(p_next_available_at, v_now + interval '30 seconds') END,
                           lease_owner      = NULL,
                           lease_token      = NULL,
                           lease_expires_at = NULL,
                           last_error       = p_last_error,
                           updated_at       = v_now
                     WHERE id = p_wakeup_id
                       AND status = 'leased'
                       AND lease_owner = p_worker_id
                       AND lease_token = p_lease_token;
                ELSE
                    UPDATE tasks.sys_wakeups
                       SET status           = p_outcome,
                           dead_lettered_at = CASE WHEN p_outcome = 'dead_letter' THEN v_now ELSE dead_lettered_at END,
                           lease_owner      = NULL,
                           lease_token      = NULL,
                           lease_expires_at = NULL,
                           last_error       = p_last_error,
                           updated_at       = v_now
                     WHERE id = p_wakeup_id
                       AND status = 'leased'
                       AND lease_owner = p_worker_id
                       AND lease_token = p_lease_token;
                END IF;

                RETURN FOUND;
            END;
            $$;

            REVOKE ALL ON FUNCTION tasks.claim_wakeup_batch_v1(text, text[], int, int) FROM PUBLIC;
            REVOKE ALL ON FUNCTION tasks.renew_wakeup_lease_v1(uuid, text, bigint, int) FROM PUBLIC;
            REVOKE ALL ON FUNCTION tasks.complete_wakeup_v1(uuid, text, bigint, text, timestamptz, text) FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION tasks.claim_wakeup_batch_v1(text, text[], int, int) TO crm_core_worker;
            GRANT EXECUTE ON FUNCTION tasks.renew_wakeup_lease_v1(uuid, text, bigint, int) TO crm_core_worker;
            GRANT EXECUTE ON FUNCTION tasks.complete_wakeup_v1(uuid, text, bigint, text, timestamptz, text) TO crm_core_worker;

            RESET ROLE;
            REVOKE CREATE ON SCHEMA tasks FROM org_tree_reader;
        SQL);

        // =====================================================================
        // 6. ENABLE + FORCE RLS Policies Across Schema `tasks`
        //    (L2-01 Outer ::uuid[] Cast; L2-06 Command-Specific 4-Policy Template A;
        //    L2-26 Worker-Restricted `tasks.sys_wakeups`)
        // =====================================================================
        $db->unprepared(<<<'SQL'
            DO $$
            DECLARE
                v_tbl text;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY[
                    'proc_field_schemas',
                    'proc_field_defs',
                    'proc_definitions',
                    'proc_versions',
                    'proc_instances',
                    'proc_custom_entities',
                    'proc_entity_stages',
                    'proc_records',
                    'tsk_projects',
                    'tsk_recurrence_rules',
                    'tsk_tasks',
                    'tsk_dependencies',
                    'proc_idx_text',
                    'proc_idx_num',
                    'proc_idx_ts',
                    'proc_idx_uuid'
                ] LOOP
                    EXECUTE format('ALTER TABLE tasks.%I ENABLE ROW LEVEL SECURITY', v_tbl);
                    EXECUTE format('ALTER TABLE tasks.%I FORCE  ROW LEVEL SECURITY', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON tasks.%I
                            AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                            USING (
                                company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_select', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON tasks.%I
                            AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                            WITH CHECK (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_insert', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON tasks.%I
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
                        CREATE POLICY %I ON tasks.%I
                            AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                            USING (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_delete', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON tasks.%I
                            AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_tbl);
                END LOOP;
            END;
            $$;

            -- L2-26: `tasks.sys_wakeups` — runtime scoped to active company; workers strictly use
            -- bounded SECURITY DEFINER API (claim_wakeup_batch_v1 / renew_wakeup_lease_v1 / complete_wakeup_v1)
            ALTER TABLE tasks.sys_wakeups ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.sys_wakeups FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_sys_wakeups_select ON tasks.sys_wakeups
                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_sys_wakeups_insert ON tasks.sys_wakeups
                AS PERMISSIVE FOR INSERT TO crm_core_runtime
                WITH CHECK (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_sys_wakeups_update ON tasks.sys_wakeups
                AS PERMISSIVE FOR UPDATE TO crm_core_runtime
                USING (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                )
                WITH CHECK (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_sys_wakeups_delete ON tasks.sys_wakeups
                AS PERMISSIVE FOR DELETE TO crm_core_runtime
                USING (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_sys_wakeups_system ON tasks.sys_wakeups
                AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            REVOKE ALL ON ALL TABLES IN SCHEMA tasks FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA tasks TO crm_core_runtime, crm_core_worker;
            -- L2-26: Explicitly revoke direct worker DML on tasks.sys_wakeups AFTER blanket grant
            -- so workers MUST execute strictly via bounded SECURITY DEFINER API!
            REVOKE INSERT, DELETE ON tasks.sys_wakeups FROM crm_core_worker;
            REVOKE UPDATE ON tasks.sys_wakeups FROM crm_core_worker;
            REVOKE TRUNCATE ON ALL TABLES IN SCHEMA tasks FROM crm_core_runtime, crm_core_worker;
            GRANT USAGE, SELECT ON SEQUENCE tasks.sys_wakeups_lease_seq TO crm_core_runtime, crm_core_worker;

            -- L2-37: Archiver & logical replicator read grants + future objects (owner AND migrator)
            GRANT SELECT ON ALL TABLES IN SCHEMA tasks TO flexcrm_archiver, flexcrm_replicator;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA tasks TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA tasks
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA tasks
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA tasks
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA tasks
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
        SQL);
    }

    public function down(): void
    {
        $conn = $this->getConnection() ?? (string) config('database.default');
        $this->assertDisposableDownAllowed($conn);

        $db = DB::connection($conn);
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS tasks.complete_wakeup_v1(uuid, text, bigint, text, timestamptz, text);
            DROP FUNCTION IF EXISTS tasks.renew_wakeup_lease_v1(uuid, text, bigint, int);
            DROP FUNCTION IF EXISTS tasks.claim_wakeup_batch_v1(text, text[], int, int);

            DROP TABLE IF EXISTS tasks.sys_wakeups;
            DROP TABLE IF EXISTS tasks.proc_idx_uuid;
            DROP TABLE IF EXISTS tasks.proc_idx_ts;
            DROP TABLE IF EXISTS tasks.proc_idx_num;
            DROP TABLE IF EXISTS tasks.proc_idx_text;
            DROP TABLE IF EXISTS tasks.tsk_dependencies;
            DROP TABLE IF EXISTS tasks.tsk_tasks;
            DROP TABLE IF EXISTS tasks.tsk_recurrence_rules;
            DROP TABLE IF EXISTS tasks.tsk_projects;
            DROP TABLE IF EXISTS tasks.proc_records;
            DROP TABLE IF EXISTS tasks.proc_entity_stages;
            DROP TABLE IF EXISTS tasks.proc_custom_entities;
            DROP TABLE IF EXISTS tasks.proc_instances;
            ALTER TABLE IF EXISTS tasks.proc_definitions DROP CONSTRAINT IF EXISTS fk_proc_definitions_published_version;
            DROP TABLE IF EXISTS tasks.proc_versions;
            DROP TABLE IF EXISTS tasks.proc_definitions;
            DROP TABLE IF EXISTS tasks.proc_field_defs;
            DROP TABLE IF EXISTS tasks.proc_field_schemas;

            DROP FUNCTION IF EXISTS tasks.trg_purge_proc_idx_orphans();
            DROP FUNCTION IF EXISTS tasks.trg_proc_versions_immutable();
            DROP FUNCTION IF EXISTS tasks.trg_proc_instances_pin_version();
            DROP SEQUENCE IF EXISTS tasks.sys_wakeups_lease_seq;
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
