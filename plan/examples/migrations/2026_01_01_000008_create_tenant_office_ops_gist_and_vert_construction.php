<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reference Laravel 13.44+ Migration (Tenant DB `acc_<hex>` — Schemas `office_ops` & `vert_construction`).
 *
 * Scope (`apps/crm-core` Wave 1.5 Calendar/Attendance + Reference Vertical `vert_construction`):
 *  - `office_ops.cal_resource_bookings`: partial `EXCLUDE USING gist (resource_id WITH =, slot WITH &&)`
 *    on finite half-open `[)` `tstzrange` `WHERE (status IN ('held', 'confirmed'))` (Safety `#9`, `#13`).
 *  - `office_ops.att_absences`: holding-safe partial `EXCLUDE USING gist (company_id WITH =, user_id WITH =,
 *    period WITH &&) WHERE (status = 'approved')` on finite `[)` `daterange` (Safety `#47`: includes
 *    `company_id WITH =`, preventing cross-company `23P01` existence oracle & enabling L2 dual employment).
 *  - Architectural Zero-Surveillance (`#46`) & Opt-In Geo/IP LNA Gate (`#45`).
 *  - `vert_construction` (ALL **17 physical `cns_*` tables** — `L2-35`, zero `float`, RU 22% VAT 425-FZ,
 *    421/pr math CHECKs, intra-schema composite FKs): `cns_objects`, `cns_wbs_nodes`,
 *    `cns_intercompany_contracts`, `cns_subcontractor_access`, `cns_estimates`, `cns_estimate_sections`,
 *    `cns_estimate_items`, `cns_estimate_resources`, `cns_estimate_coefficients`, `cns_change_orders`,
 *    `cns_requests`, `cns_request_items`, `cns_work_orders`, `cns_works`, `cns_ks_acts`,
 *    `cns_ks_act_lines`, `cns_external_submissions`.
 *  - Fail-closed command-specific `AS RESTRICTIVE FOR SELECT/INSERT/UPDATE/DELETE` subcontractor RLS
 *    policies across ALL 17 `cns_*` tables with positive `flexcrm.active_role_slug` allowlist (`L2-07`, `L2-08`, `L2-35`).
 *  - `cns_ks_acts` forward-only FSM (`pending_sign`, whole-row post-signature allowlist incl. `id` + 402-FZ Hold)
 *    & `cns_ks_act_lines` CO-safe functional unique index + deterministic `ORDER BY id ASC FOR UPDATE`
 *    header-locking immutability trigger (`L2-24`) + anti-overbilling `verify_ks_items_headroom()`.
 *  - Command-specific 4-policy Template A `ENABLE + FORCE ROW LEVEL SECURITY` with outer `::uuid[]`
 *    cast (`L2-01`, `L2-06`) on every table + `L2-37` archiver/replicator default privileges for owner & migrator.
 *
 * @see plan/specs/ddl/06-ai-commerce-verticals-ops.md
 * @see plan/decisions/09-verticals-calendar-attendance.md (ADR-067..ADR-074)
 */
return new class extends Migration
{
    /** @var string|null */
    protected $connection = 'tenant_direct';

    public function up(): void
    {
        $conn = $this->getConnection() ?? (string) config('database.default');
        $db = DB::connection($conn);
        $schema = Schema::connection($conn);

        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';

            CREATE SCHEMA IF NOT EXISTS office_ops        AUTHORIZATION crm_core_owner;
            CREATE SCHEMA IF NOT EXISTS vert_construction AUTHORIZATION crm_core_owner;

            REVOKE ALL ON SCHEMA office_ops, vert_construction FROM PUBLIC;
            GRANT USAGE ON SCHEMA office_ops, vert_construction
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator,
                   flexcrm_archiver, flexcrm_replicator;
        SQL);

        // =====================================================================
        // 1. Schema `office_ops`: Calendar Resource Booking GiST (#9) &
        //    Holding-Safe Attendance Absence Anti-Overlap GiST (#47)
        // =====================================================================

        // 1.1 Supporting Calendar Tables (`cal_calendars`, `cal_resources`, `cal_events`, `cal_booking_consents`)
        $schema->create('office_ops.cal_calendars', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->string('kind', 16);
            $table->uuid('owner_user_id')->nullable();
            $table->uuid('group_id')->nullable();
            $table->string('name', 160);
            $table->string('caldav_uri', 160);
            $table->bigInteger('sync_token_seq')->default(1);
            $table->string('ctag', 64);
            $table->string('company_default_acl', 16)->default('view_busy');
            $table->boolean('is_default')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'caldav_uri'], 'uq_cal_calendars_uri');
        });

        $schema->create('office_ops.cal_resources', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('calendar_id')->unique('uq_cal_resources_calendar');
            $table->string('kind', 24);
            $table->string('code', 64);
            $table->string('name', 160);
            $table->integer('capacity')->default(1);
            $table->smallInteger('booking_window_days')->default(180);
            $table->boolean('is_active')->default(true);
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('calendar_id', 'fk_cal_resources_calendar')
                ->references('id')->on('office_ops.cal_calendars')->restrictOnDelete();
            $table->unique(['company_id', 'code'], 'uq_cal_resources_code');
        });

        $schema->create('office_ops.cal_events', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('calendar_id');
            $table->string('ical_uid', 255);
            $table->string('title', 320);
            $table->string('status', 16)->default('confirmed');
            $table->string('visibility', 16)->default('default');
            $table->string('transparency', 16)->default('opaque');
            $table->string('timezone', 64)->default('Europe/Moscow');
            $table->timestamp('dtstart_local');
            $table->timestampTz('dtstart_utc');
            $table->integer('duration_seconds');
            $table->text('rrule')->nullable();
            $table->uuid('paired_crm_activity_id')->nullable(); // Logical ref to crm.crm_activities (V3)
            $table->smallInteger('buffer_before_minutes')->default(0);
            $table->smallInteger('buffer_after_minutes')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('calendar_id', 'fk_cal_events_calendar')
                ->references('id')->on('office_ops.cal_calendars')->cascadeOnDelete();
            $table->unique(['calendar_id', 'ical_uid'], 'uq_cal_events_ical_uid');
        });

        // 1.2 office_ops.cal_resource_bookings (Safety #9 partial GiST `[)`, #13 staged nullable v2 cols)
        $db->unprepared(<<<'SQL'
            ALTER TABLE office_ops.cal_calendars
                ADD CONSTRAINT chk_cal_calendars_kind CHECK (kind IN ('personal', 'group', 'company', 'resource')),
                ADD CONSTRAINT chk_cal_calendars_acl  CHECK (company_default_acl IN ('none', 'view_busy', 'view', 'edit'));

            ALTER TABLE office_ops.cal_resources
                ADD CONSTRAINT chk_cal_resources_kind     CHECK (kind IN ('meeting_room', 'equipment', 'vehicle')),
                ADD CONSTRAINT chk_cal_resources_capacity CHECK (capacity > 0),
                ADD CONSTRAINT chk_cal_resources_window   CHECK (booking_window_days BETWEEN 1 AND 365);

            ALTER TABLE office_ops.cal_events
                ADD CONSTRAINT chk_cal_events_duration CHECK (duration_seconds BETWEEN 1 AND 31622400),
                ADD CONSTRAINT chk_cal_events_buffers  CHECK (buffer_before_minutes BETWEEN 0 AND 120 AND buffer_after_minutes BETWEEN 0 AND 120);

            CREATE TABLE office_ops.cal_resource_bookings (
                id                uuid        PRIMARY KEY DEFAULT uuidv7(),
                company_id        uuid        NOT NULL,
                resource_id       uuid        NOT NULL REFERENCES office_ops.cal_resources (id) ON DELETE RESTRICT,
                event_id          uuid        NULL REFERENCES office_ops.cal_events (id) ON DELETE SET NULL,
                event_instance_id uuid        NULL, -- Staged for v2 per-instance GiST (#13)
                booking_group_id  uuid        NULL, -- Staged for v2 (#13)
                booked_by_user_id uuid        NOT NULL,
                slot              tstzrange   NOT NULL,
                status            varchar(16) NOT NULL DEFAULT 'held',
                held_until        timestamptz NULL,
                idempotency_key   varchar(96) NOT NULL,
                created_at        timestamptz NOT NULL DEFAULT now(),
                updated_at        timestamptz NOT NULL DEFAULT now(),

                CONSTRAINT chk_cal_resource_bookings_status
                    CHECK (status IN ('held', 'confirmed', 'cancelled', 'expired', 'released')),
                -- Strict finite half-open [) tstzrange
                CONSTRAINT chk_cal_resource_bookings_slot_half_open
                    CHECK (
                        NOT isempty(slot)
                        AND lower_inc(slot)
                        AND NOT upper_inc(slot)
                        AND NOT lower_inf(slot)
                        AND NOT upper_inf(slot)
                    ),
                CONSTRAINT chk_cal_resource_bookings_hold_ttl
                    CHECK (status <> 'held' OR held_until IS NOT NULL),
                -- Safety #9: Storage-layer non-overlap via ext.btree_gist (SQLSTATE 23P01 -> HTTP 409)
                CONSTRAINT excl_cal_resource_bookings_no_overlap
                    EXCLUDE USING gist (
                        resource_id ext.gist_uuid_ops WITH =,
                        slot                          WITH &&
                    ) WHERE (status IN ('held', 'confirmed'))
            );

            CREATE UNIQUE INDEX uq_cal_resource_bookings_idempotency
                ON office_ops.cal_resource_bookings (company_id, idempotency_key);
            CREATE INDEX idx_cal_resource_bookings_held_expiry
                ON office_ops.cal_resource_bookings (held_until ASC)
                WHERE status = 'held';
        SQL);

        // 1.3 office_ops.att_absences (Safety #47: partial GiST WITH `company_id WITH =`!)
        $db->unprepared(<<<'SQL'
            CREATE TABLE office_ops.att_absences (
                id                  uuid        PRIMARY KEY DEFAULT uuidv7(),
                company_id          uuid        NOT NULL,
                user_id             uuid        NOT NULL,
                kind                varchar(24) NOT NULL,
                granularity         varchar(16) NOT NULL DEFAULT 'full_day',
                period              daterange   NOT NULL,
                status              varchar(16) NOT NULL DEFAULT 'requested',
                sick_leave_reason   varchar(24) NULL,
                parent_absence_id   uuid        NULL REFERENCES office_ops.att_absences (id) ON DELETE RESTRICT,
                restored_days_credit smallint   NOT NULL DEFAULT 0,
                document_ref        text        NULL,
                deputy_user_id      uuid        NULL,
                approved_by_user_id uuid        NULL,
                approved_at         timestamptz NULL,
                created_at          timestamptz NOT NULL DEFAULT now(),
                updated_at          timestamptz NOT NULL DEFAULT now(),

                CONSTRAINT chk_att_absences_kind
                    CHECK (kind IN (
                        'vacation', 'additional_vacation', 'sick_leave',
                        'day_off', 'unpaid_leave', 'business_trip', 'truancy'
                    )),
                CONSTRAINT chk_att_absences_granularity
                    CHECK (granularity IN ('full_day', 'partial_day')),
                CONSTRAINT chk_att_absences_status
                    CHECK (status IN ('requested', 'approved', 'rejected', 'cancelled', 'superseded')),
                CONSTRAINT chk_att_absences_sick_reason
                    CHECK (
                        sick_leave_reason IS NULL
                        OR sick_leave_reason IN ('own_illness', 'child_care', 'family_care', 'maternity', 'quarantine')
                    ),
                -- Strict finite half-open [) daterange
                CONSTRAINT chk_att_absences_period_half_open
                    CHECK (
                        NOT isempty(period)
                        AND lower_inc(period)
                        AND NOT upper_inc(period)
                        AND NOT lower_inf(period)
                        AND NOT upper_inf(period)
                    ),
                -- Safety #47 (C-6 Fix): MUST include `company_id WITH =` to prevent cross-company 23P01 oracle
                -- and support L2 holding dual-employment (внутреннее совместительство).
                CONSTRAINT excl_att_absences_no_overlap
                    EXCLUDE USING gist (
                        company_id ext.gist_uuid_ops WITH =,
                        user_id    ext.gist_uuid_ops WITH =,
                        period                       WITH &&
                    ) WHERE (status = 'approved')
            );

            CREATE INDEX idx_att_absences_user_period
                ON office_ops.att_absences (company_id, user_id, status);
        SQL);

        // 1.4 office_ops.att_tenant_compliance_settings (Safety #45 Opt-In Geo/IP LNA Gate; #46 Zero Surveillance)
        $schema->create('office_ops.att_tenant_compliance_settings', static function (Blueprint $table): void {
            $table->uuid('company_id')->primary();
            $table->boolean('geo_ip_control_enabled')->default(false);
            $table->string('lna_policy_version', 64)->nullable();
            $table->text('lna_document_ref')->nullable();
            $table->uuid('lna_disclaimer_accepted_by')->nullable();
            $table->timestampTz('lna_disclaimer_accepted_at')->nullable();
            $table->timestampTz('rkn_notification_confirmed_at')->nullable();
            $table->smallInteger('raw_geo_retention_hours')->default(24);
            $table->timestampTz('updated_at')->useCurrent();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE office_ops.att_tenant_compliance_settings
                ADD CONSTRAINT chk_att_compliance_retention
                    CHECK (raw_geo_retention_hours BETWEEN 1 AND 72),
                ADD CONSTRAINT chk_att_compliance_lna_required
                    CHECK (
                        NOT geo_ip_control_enabled
                        OR (
                            lna_policy_version IS NOT NULL
                            AND lna_document_ref IS NOT NULL
                            AND lna_disclaimer_accepted_by IS NOT NULL
                            AND lna_disclaimer_accepted_at IS NOT NULL
                            AND rkn_notification_confirmed_at IS NOT NULL
                        )
                    );
        SQL);

        // =====================================================================
        // 2. Schema `vert_construction`: Objects, Intercompany Contracts,
        //    Estimates (421/pr), Subcontractor Access + RESTRICTIVE RLS,
        //    KS-2/KS-3 Acts & CO-Safe `cns_ks_act_lines` + Anti-Overbilling Trigger
        // =====================================================================

        // 2.1 vert_construction.cns_objects
        $schema->create('vert_construction.cns_objects', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->string('code', 64);
            $table->string('name', 320);
            $table->string('object_kind', 32)->default('capital_construction');
            $table->string('status', 24)->default('planning');
            $table->boolean('is_special_status_pp223')->default(false);
            $table->boolean('is_hazardous_complex')->default(false);
            $table->uuid('crm_deal_id')->nullable();             // Logical ref (V3)
            $table->uuid('customer_crm_company_id')->nullable(); // Logical ref (V3)
            $table->uuid('vaulter_drive_id')->nullable();        // Logical ref (V3)
            $table->uuid('chatom_channel_id')->nullable();       // Logical ref (V3)
            $table->bigInteger('contract_amount_excl_vat_minor')->default(0);
            $table->smallInteger('default_vat_rate_bps')->default(2200); // RU 22% VAT (425-FZ)
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_objects_company_id');
            $table->unique(['company_id', 'code'], 'uq_cns_objects_code');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_objects
                ADD CONSTRAINT chk_cns_objects_amount CHECK (contract_amount_excl_vat_minor >= 0),
                ADD CONSTRAINT chk_cns_objects_vat_bps CHECK (default_vat_rate_bps IN (0, 500, 700, 1000, 2000, 2200));
        SQL);

        // 2.1b vert_construction.cns_wbs_nodes (L2-35: WBS cost hierarchy with ext.ltree + GiST)
        $schema->create('vert_construction.cns_wbs_nodes', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('object_id');
            $table->uuid('parent_wbs_id')->nullable();
            $table->string('cost_code', 64);
            $table->string('name', 320);
            $table->string('cost_type', 32)->default('smr');
            $table->bigInteger('budget_limit_minor')->default(0);
            $table->integer('sort_order')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_wbs_nodes_company_id');
            $table->unique(['company_id', 'object_id', 'cost_code'], 'uq_cns_wbs_nodes_code');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_wbs_nodes
                ADD COLUMN path ext.ltree NOT NULL,
                ADD CONSTRAINT fk_cns_wbs_nodes_object
                    FOREIGN KEY (company_id, object_id)
                    REFERENCES vert_construction.cns_objects (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_wbs_nodes_parent
                    FOREIGN KEY (company_id, parent_wbs_id)
                    REFERENCES vert_construction.cns_wbs_nodes (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_wbs_nodes_cost_type
                    CHECK (cost_type IN ('smr', 'materials', 'equipment', 'pir', 'subcontract', 'overhead', 'other')),
                ADD CONSTRAINT chk_cns_wbs_nodes_budget
                    CHECK (budget_limit_minor >= 0),
                ADD CONSTRAINT chk_cns_wbs_nodes_no_self
                    CHECK (parent_wbs_id IS NULL OR parent_wbs_id <> id);

            CREATE INDEX idx_cns_wbs_nodes_path_gist
                ON vert_construction.cns_wbs_nodes
                USING gist (company_id ext.gist_uuid_ops, object_id ext.gist_uuid_ops, path ext.gist_ltree_ops(siglen=64));
        SQL);

        // 2.2 vert_construction.cns_intercompany_contracts (L2 holding dual-projection mirroring)
        $schema->create('vert_construction.cns_intercompany_contracts', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('object_id');
            $table->uuid('counterparty_l2_company_id');
            $table->string('role_side', 16);
            $table->uuid('mirror_contract_id')->nullable();
            $table->string('contract_number', 64);
            $table->smallInteger('gc_service_fee_bps')->default(0);
            $table->smallInteger('retention_bps')->default(0);
            $table->bigInteger('contract_amount_excl_vat_minor')->default(0);
            $table->string('status', 24)->default('active');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_intercompany_company_id');
            $table->unique(['company_id', 'contract_number'], 'uq_cns_intercompany_number');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_intercompany_contracts
                ADD CONSTRAINT fk_cns_intercompany_object
                    FOREIGN KEY (company_id, object_id)
                    REFERENCES vert_construction.cns_objects (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_intercompany_distinct_l2
                    CHECK (counterparty_l2_company_id <> company_id),
                ADD CONSTRAINT chk_cns_intercompany_role_side
                    CHECK (role_side IN ('gc', 'subcontractor')),
                ADD CONSTRAINT chk_cns_intercompany_bps
                    CHECK (gc_service_fee_bps BETWEEN 0 AND 5000 AND retention_bps BETWEEN 0 AND 5000),
                ADD CONSTRAINT chk_cns_intercompany_amount
                    CHECK (contract_amount_excl_vat_minor >= 0);
        SQL);

        // 2.3 vert_construction.cns_estimates & cns_estimate_items (421/pr exact math, ZERO float)
        $schema->create('vert_construction.cns_estimates', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('object_id');
            $table->string('estimate_code', 64);
            $table->integer('version_no')->default(1);
            $table->string('method', 16)->default('rim');
            $table->string('normative_base', 64)->default('fsnb_2022');
            $table->string('status', 24)->default('draft');
            $table->bigInteger('total_excl_vat_minor')->default(0);
            $table->smallInteger('vat_rate_bps')->default(2200);
            $table->bigInteger('total_vat_minor')->default(0);
            $table->bigInteger('total_incl_vat_minor')->default(0);
            $table->jsonb('validation_report_json')->default(DB::raw("'{}'::jsonb"));
            $table->uuid('legal_hold_id')->nullable();
            $table->timestampTz('legal_hold_until')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_estimates_company_id');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_estimates
                ADD CONSTRAINT fk_cns_estimates_object
                    FOREIGN KEY (company_id, object_id)
                    REFERENCES vert_construction.cns_objects (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_estimates_method
                    CHECK (method IN ('bim_smr', 'bim_elements', 'rim')),
                ADD CONSTRAINT chk_cns_estimates_status
                    CHECK (status IN (
                        'draft', 'ai_auditing', 'audit_issues', 'in_approval',
                        'approved_immutable', 'superseded', 'rejected', 'archived', 'cancelled'
                    )),
                ADD CONSTRAINT chk_cns_estimates_vat_bps
                    CHECK (vat_rate_bps IN (0, 500, 700, 1000, 2000, 2200)),
                ADD CONSTRAINT chk_cns_estimates_totals
                    CHECK (
                        total_excl_vat_minor >= 0
                        AND total_vat_minor >= 0
                        AND total_incl_vat_minor = total_excl_vat_minor + total_vat_minor
                    );

            CREATE UNIQUE INDEX uq_cns_estimates_approved_code
                ON vert_construction.cns_estimates (company_id, object_id, estimate_code)
                WHERE status = 'approved_immutable';
        SQL);

        // 2.3b vert_construction.cns_estimate_sections (L2-35: hierarchical estimate sections)
        $schema->create('vert_construction.cns_estimate_sections', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('estimate_id');
            $table->uuid('parent_section_id')->nullable();
            $table->string('code', 64);
            $table->string('name', 320);
            $table->integer('sort_order')->default(0);
            $table->bigInteger('subtotal_excl_vat_minor')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_estimate_sections_company_id');
            $table->unique(['company_id', 'estimate_id', 'code'], 'uq_cns_estimate_sections_code');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_estimate_sections
                ADD CONSTRAINT fk_cns_estimate_sections_estimate
                    FOREIGN KEY (company_id, estimate_id)
                    REFERENCES vert_construction.cns_estimates (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_estimate_sections_parent
                    FOREIGN KEY (company_id, parent_section_id)
                    REFERENCES vert_construction.cns_estimate_sections (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_estimate_sections_nonneg
                    CHECK (subtotal_excl_vat_minor >= 0 AND (parent_section_id IS NULL OR parent_section_id <> id));
        SQL);

        $schema->create('vert_construction.cns_estimate_items', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('estimate_id');
            $table->uuid('section_id')->nullable();
            $table->uuid('wbs_node_id')->nullable();
            $table->integer('position_no');
            $table->string('gesn_fer_code', 64)->nullable();
            $table->text('name');
            $table->string('unit_code', 32);
            $table->decimal('qty', 18, 4);
            $table->decimal('approved_co_delta_qty', 18, 4)->default(0);
            $table->bigInteger('ozp_base_minor')->default(0);
            $table->bigInteger('em_base_minor')->default(0);
            $table->bigInteger('zpm_base_minor')->default(0);
            $table->bigInteger('mat_base_minor')->default(0);
            $table->bigInteger('ozp_cur_minor')->default(0);
            $table->bigInteger('em_cur_minor')->default(0);
            $table->bigInteger('zpm_cur_minor')->default(0);
            $table->bigInteger('mat_cur_minor')->default(0);
            $table->bigInteger('direct_cur_minor')->default(0);
            $table->bigInteger('fot_cur_minor')->default(0);
            $table->bigInteger('nr_cur_minor')->default(0);
            $table->bigInteger('sp_cur_minor')->default(0);
            $table->bigInteger('total_cur_minor')->default(0);

            $table->unique(['company_id', 'id'], 'uq_cns_estimate_items_company_id');
            $table->unique(['company_id', 'estimate_id', 'position_no'], 'uq_cns_estimate_items_pos');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_estimate_items
                ADD CONSTRAINT fk_cns_estimate_items_estimate
                    FOREIGN KEY (company_id, estimate_id)
                    REFERENCES vert_construction.cns_estimates (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_estimate_items_section
                    FOREIGN KEY (company_id, section_id)
                    REFERENCES vert_construction.cns_estimate_sections (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_estimate_items_wbs
                    FOREIGN KEY (company_id, wbs_node_id)
                    REFERENCES vert_construction.cns_wbs_nodes (company_id, id)
                    ON DELETE RESTRICT,
                -- Exact 421/pr arithmetic invariants (ZPM <= EM, PZ = OZP + EM + MAT, FOT = OZP + ZPM)
                ADD CONSTRAINT chk_cns_est_items_421pr
                    CHECK (
                        position_no >= 1
                        AND qty >= 0
                        AND qty + approved_co_delta_qty >= 0
                        AND zpm_base_minor <= em_base_minor
                        AND zpm_cur_minor  <= em_cur_minor
                        AND direct_cur_minor = ozp_cur_minor + em_cur_minor + mat_cur_minor
                        AND fot_cur_minor    = ozp_cur_minor + zpm_cur_minor
                        AND total_cur_minor  = direct_cur_minor + nr_cur_minor + sp_cur_minor
                    );
        SQL);

        // 2.3c vert_construction.cns_estimate_resources (L2-35: 421/pr RIM/BIM resource breakdown)
        $schema->create('vert_construction.cns_estimate_resources', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('estimate_item_id');
            $table->string('resource_type', 24);
            $table->string('ksr_code', 64)->nullable();
            $table->text('name');
            $table->string('unit_code', 32);
            $table->string('price_source', 32)->default('fgis_cs');
            $table->decimal('norm_per_unit', 18, 7)->default(0);
            $table->decimal('qty_total', 18, 7)->default(0);
            $table->decimal('index_gosr', 18, 7)->default(1);
            $table->bigInteger('unit_price_minor')->default(0);
            $table->bigInteger('total_cur_minor')->default(0);
            $table->date('ka_quote_date')->nullable();
            $table->string('ka_supplier_inn', 12)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_estimate_resources_company_id');
            $table->index(['company_id', 'estimate_item_id'], 'idx_cns_estimate_resources_item');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_estimate_resources
                ADD CONSTRAINT fk_cns_estimate_resources_item
                    FOREIGN KEY (company_id, estimate_item_id)
                    REFERENCES vert_construction.cns_estimate_items (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_estimate_resources_type
                    CHECK (resource_type IN ('labor', 'machine', 'operator', 'material', 'equipment', 'transport')),
                ADD CONSTRAINT chk_cns_estimate_resources_source
                    CHECK (price_source IN ('fgis_cs', 'ka_quote', 'fsbc', 'tssc', 'manual')),
                ADD CONSTRAINT chk_cns_estimate_resources_values
                    CHECK (
                        norm_per_unit >= 0
                        AND qty_total >= 0
                        AND index_gosr > 0
                        AND unit_price_minor >= 0
                        AND total_cur_minor >= 0
                    );
        SQL);

        // 2.3d vert_construction.cns_estimate_coefficients (L2-35: 421/pr multipliers & legal basis)
        $schema->create('vert_construction.cns_estimate_coefficients', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('estimate_id');
            $table->uuid('estimate_item_id')->nullable();
            $table->string('apply_target', 32);
            $table->decimal('factor_value', 18, 7);
            $table->text('legal_basis');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_estimate_coeffs_company_id');
            $table->index(['company_id', 'estimate_id', 'estimate_item_id'], 'idx_cns_estimate_coeffs_lookup');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_estimate_coefficients
                ADD CONSTRAINT fk_cns_estimate_coeffs_estimate
                    FOREIGN KEY (company_id, estimate_id)
                    REFERENCES vert_construction.cns_estimates (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_estimate_coeffs_item
                    FOREIGN KEY (company_id, estimate_item_id)
                    REFERENCES vert_construction.cns_estimate_items (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_estimate_coeffs_target
                    CHECK (apply_target IN ('ozp', 'em', 'zpm', 'mat', 'nr', 'sp', 'direct', 'total')),
                ADD CONSTRAINT chk_cns_estimate_coeffs_factor
                    CHECK (factor_value > 0);
        SQL);

        // 2.4 vert_construction.cns_change_orders
        $schema->create('vert_construction.cns_change_orders', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('object_id');
            $table->uuid('estimate_id');
            $table->string('co_number', 64);
            $table->string('status', 16)->default('draft');
            $table->bigInteger('delta_amount_excl_vat_minor')->default(0);
            $table->jsonb('item_deltas_json')->default(DB::raw("'[]'::jsonb"));
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_change_orders_company_id');
            $table->unique(['company_id', 'estimate_id', 'co_number'], 'uq_cns_change_orders_num');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_change_orders
                ADD CONSTRAINT fk_cns_change_orders_object
                    FOREIGN KEY (company_id, object_id)
                    REFERENCES vert_construction.cns_objects (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_change_orders_estimate
                    FOREIGN KEY (company_id, estimate_id)
                    REFERENCES vert_construction.cns_estimates (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_change_orders_status
                    CHECK (status IN ('draft', 'in_approval', 'approved', 'rejected', 'cancelled'));
        SQL);

        // 2.4b vert_construction.cns_requests & cns_request_items (L2-35: material/subcontract procurement)
        $schema->create('vert_construction.cns_requests', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('object_id');
            $table->string('request_number', 64);
            $table->string('request_kind', 24)->default('material');
            $table->string('status', 24)->default('draft');
            $table->boolean('budget_checked')->default(false);
            $table->boolean('has_over_budget_items')->default(false);
            $table->uuid('commerz_order_id')->nullable(); // Logical ref to commerce.cmz_orders (V3)
            $table->uuid('requested_by');
            $table->date('needed_by_date')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_requests_company_id');
            $table->unique(['company_id', 'object_id', 'request_number'], 'uq_cns_requests_number');
        });

        $schema->create('vert_construction.cns_request_items', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('request_id');
            $table->uuid('estimate_item_id');
            $table->integer('line_no');
            $table->text('name');
            $table->string('unit_code', 32);
            $table->decimal('requested_qty', 18, 4);
            $table->decimal('fulfilled_qty', 18, 4)->default(0);
            $table->bigInteger('unit_budget_minor')->default(0);
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_request_items_company_id');
            $table->unique(['company_id', 'request_id', 'line_no'], 'uq_cns_request_items_line');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_requests
                ADD CONSTRAINT fk_cns_requests_object
                    FOREIGN KEY (company_id, object_id)
                    REFERENCES vert_construction.cns_objects (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_requests_kind
                    CHECK (request_kind IN ('material', 'equipment', 'subcontract', 'service')),
                ADD CONSTRAINT chk_cns_requests_status
                    CHECK (status IN (
                        'draft', 'in_approval', 'approved', 'ordered',
                        'partially_fulfilled', 'fulfilled', 'rejected', 'cancelled'
                    ));

            ALTER TABLE vert_construction.cns_request_items
                ADD CONSTRAINT fk_cns_request_items_request
                    FOREIGN KEY (company_id, request_id)
                    REFERENCES vert_construction.cns_requests (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_request_items_est_item
                    FOREIGN KEY (company_id, estimate_item_id)
                    REFERENCES vert_construction.cns_estimate_items (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_request_items_qty
                    CHECK (
                        line_no >= 1
                        AND requested_qty > 0
                        AND fulfilled_qty >= 0
                        AND fulfilled_qty <= requested_qty
                        AND unit_budget_minor >= 0
                    );
        SQL);

        // 2.5 vert_construction.cns_work_orders, cns_subcontractor_access & cns_works (KS-6a)
        $schema->create('vert_construction.cns_work_orders', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('object_id');
            $table->uuid('wbs_node_id')->nullable();
            $table->uuid('intercompany_contract_id')->nullable();
            $table->string('code', 64);
            $table->string('assignee_kind', 32);
            $table->uuid('contractor_crm_company_id')->nullable(); // Logical ref to crm.crm_companies (V3)
            $table->string('status', 24)->default('draft');
            $table->bigInteger('subcontract_amount_minor')->default(0);
            $table->uuid('tsk_task_id')->nullable();               // Logical ref (V3)
            $table->uuid('chatom_channel_id')->nullable();         // Logical ref (V3)
            $table->uuid('vaulter_photo_folder_id')->nullable();   // Logical ref (V3)
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_work_orders_company_id');
            $table->unique(['company_id', 'object_id', 'code'], 'uq_cns_work_orders_code');
        });

        $schema->create('vert_construction.cns_subcontractor_access', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('object_id');
            $table->uuid('work_order_id');
            $table->uuid('contractor_crm_company_id'); // Matches session GUC `flexcrm.actor_crm_company_id`
            $table->string('access_scope', 24)->default('work_order_readonly');
            $table->uuid('granted_by');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_subcon_access_company_id');
            $table->index(['company_id', 'contractor_crm_company_id', 'object_id'], 'idx_cns_subcon_access_lookup');
        });

        // 2.5b vert_construction.cns_works (L2-35: KS-6a daily site progress log)
        $schema->create('vert_construction.cns_works', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('object_id');
            $table->uuid('work_order_id');
            $table->uuid('estimate_item_id');
            $table->uuid('contractor_crm_company_id')->nullable();
            $table->date('work_date');
            $table->decimal('executed_qty', 18, 4);
            $table->string('qc_status', 24)->default('logged');
            $table->uuid('logged_by');
            $table->uuid('verified_by')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_works_company_id');
            $table->index(['company_id', 'work_order_id', 'work_date'], 'idx_cns_works_wo_date');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_work_orders
                ADD CONSTRAINT fk_cns_work_orders_object
                    FOREIGN KEY (company_id, object_id)
                    REFERENCES vert_construction.cns_objects (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_work_orders_wbs
                    FOREIGN KEY (company_id, wbs_node_id)
                    REFERENCES vert_construction.cns_wbs_nodes (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_work_orders_intercompany
                    FOREIGN KEY (company_id, intercompany_contract_id)
                    REFERENCES vert_construction.cns_intercompany_contracts (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_work_orders_assignee_kind
                    CHECK (assignee_kind IN ('own_crew', 'external_subcontractor', 'l2_holding_subcontractor')),
                ADD CONSTRAINT chk_cns_work_orders_amount
                    CHECK (subcontract_amount_minor >= 0);

            ALTER TABLE vert_construction.cns_subcontractor_access
                ADD CONSTRAINT fk_cns_subcon_access_object
                    FOREIGN KEY (company_id, object_id)
                    REFERENCES vert_construction.cns_objects (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_subcon_access_wo
                    FOREIGN KEY (company_id, work_order_id)
                    REFERENCES vert_construction.cns_work_orders (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_subcon_access_scope
                    CHECK (access_scope IN ('work_order_readonly', 'work_order_ks6a_log', 'work_order_ks2_submit'));

            CREATE UNIQUE INDEX uq_cns_subcon_access_active_grant
                ON vert_construction.cns_subcontractor_access (company_id, work_order_id, contractor_crm_company_id)
                WHERE revoked_at IS NULL;

            ALTER TABLE vert_construction.cns_works
                ADD COLUMN photo_node_ids uuid[] NOT NULL DEFAULT ARRAY[]::uuid[],
                ADD CONSTRAINT fk_cns_works_object
                    FOREIGN KEY (company_id, object_id)
                    REFERENCES vert_construction.cns_objects (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_works_wo
                    FOREIGN KEY (company_id, work_order_id)
                    REFERENCES vert_construction.cns_work_orders (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_works_est_item
                    FOREIGN KEY (company_id, estimate_item_id)
                    REFERENCES vert_construction.cns_estimate_items (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_works_qty
                    CHECK (executed_qty > 0),
                ADD CONSTRAINT chk_cns_works_qc_status
                    CHECK (qc_status IN ('logged', 'verified_pto', 'rejected'));
        SQL);

        // 2.6 vert_construction.cns_ks_acts (KS-2 / KS-3 / bundle + 22% VAT + Retentions + 402-FZ Hold)
        $schema->create('vert_construction.cns_ks_acts', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('object_id');
            $table->uuid('estimate_id');
            $table->uuid('work_order_id')->nullable();
            $table->uuid('contractor_crm_company_id')->nullable();
            $table->string('act_number', 64);
            $table->string('act_kind', 24);
            $table->string('act_direction', 24);
            $table->string('status', 24)->default('draft');
            $table->date('period_from');
            $table->date('period_to');
            $table->bigInteger('cum_since_start_excl_vat_minor')->default(0);
            $table->bigInteger('cum_since_year_excl_vat_minor')->default(0);
            $table->bigInteger('period_excl_vat_minor')->default(0);
            $table->smallInteger('vat_rate_bps')->default(2200);
            $table->bigInteger('period_vat_minor')->default(0);
            $table->bigInteger('period_incl_vat_minor')->default(0);
            $table->bigInteger('retention_minor')->default(0);
            $table->bigInteger('advance_offset_minor')->default(0);
            $table->bigInteger('gc_fee_minor')->default(0);
            $table->bigInteger('net_payable_minor')->default(0);
            $table->string('retention_class', 24)->default('oks_permanent');
            $table->uuid('legal_hold_id')->nullable();
            $table->timestampTz('legal_hold_until')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_ks_acts_company_id');
            $table->unique(['company_id', 'object_id', 'act_kind', 'act_number'], 'uq_cns_ks_acts_number');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_ks_acts
                ADD CONSTRAINT fk_cns_ks_acts_object
                    FOREIGN KEY (company_id, object_id)
                    REFERENCES vert_construction.cns_objects (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_ks_acts_estimate
                    FOREIGN KEY (company_id, estimate_id)
                    REFERENCES vert_construction.cns_estimates (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_ks_acts_wo
                    FOREIGN KEY (company_id, work_order_id)
                    REFERENCES vert_construction.cns_work_orders (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_ks_acts_kind
                    CHECK (act_kind IN ('ks2', 'ks3', 'ks2_ks3_bundle')),
                ADD CONSTRAINT chk_cns_ks_acts_direction
                    CHECK (act_direction IN ('client_outbound', 'subcontract_inbound', 'subcontract_outbound')),
                ADD CONSTRAINT chk_cns_ks_acts_status
                    CHECK (status IN (
                        'draft', 'in_review', 'pending_sign', 'signed_locked',
                        'sent_edo', 'counterparty_signed', 'rejected', 'cancelled'
                    )),
                ADD CONSTRAINT chk_cns_ks_acts_period
                    CHECK (period_to >= period_from),
                ADD CONSTRAINT chk_cns_ks_acts_vat_bps
                    CHECK (vat_rate_bps IN (0, 500, 700, 1000, 2000, 2200)),
                ADD CONSTRAINT chk_cns_ks_acts_retention_class
                    CHECK (retention_class IN ('repair_5y', 'oks_permanent', 'gph_50y')),
                ADD CONSTRAINT chk_cns_ks_acts_totals
                    CHECK (
                        period_excl_vat_minor >= 0
                        AND period_vat_minor >= 0
                        AND period_incl_vat_minor = period_excl_vat_minor + period_vat_minor
                        AND retention_minor >= 0
                        AND advance_offset_minor >= 0
                        AND gc_fee_minor >= 0
                        AND net_payable_minor = period_incl_vat_minor - retention_minor - advance_offset_minor - gc_fee_minor
                    );
        SQL);

        // 2.7 vert_construction.cns_ks_act_lines (CO-safe functional UNIQUE + Anti-Overbilling Trigger)
        $schema->create('vert_construction.cns_ks_act_lines', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('ks_act_id');
            $table->uuid('estimate_item_id');
            $table->uuid('change_order_id')->nullable();
            $table->integer('line_no');
            $table->decimal('accepted_qty', 18, 4);
            $table->bigInteger('unit_price_minor');
            $table->bigInteger('line_total_minor');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_ks_act_lines_company_id');
            $table->index(['company_id', 'estimate_item_id', 'ks_act_id'], 'idx_cns_ks_act_lines_item_lookup');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_ks_act_lines
                ADD COLUMN source_work_ids uuid[] NOT NULL DEFAULT ARRAY[]::uuid[],
                ADD CONSTRAINT fk_cns_ks_act_lines_act
                    FOREIGN KEY (company_id, ks_act_id)
                    REFERENCES vert_construction.cns_ks_acts (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_ks_act_lines_item
                    FOREIGN KEY (company_id, estimate_item_id)
                    REFERENCES vert_construction.cns_estimate_items (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT fk_cns_ks_act_lines_co
                    FOREIGN KEY (company_id, change_order_id)
                    REFERENCES vert_construction.cns_change_orders (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_ks_act_lines_positive
                    CHECK (line_no >= 1 AND accepted_qty > 0 AND unit_price_minor >= 0 AND line_total_minor >= 0);

            -- C-10 Fix: CO-safe composite UNIQUE permitting 1 base remainder line (NULL) + N approved CO lines
            CREATE UNIQUE INDEX uq_cns_ks_act_lines_item_co
                ON vert_construction.cns_ks_act_lines (
                    company_id,
                    ks_act_id,
                    estimate_item_id,
                    COALESCE(change_order_id, '00000000-0000-0000-0000-000000000000'::uuid)
                );

            -- Concurrency-safe KS-2 Anti-Overbilling Verification (ORDER BY id ASC FOR NO KEY UPDATE)
            CREATE OR REPLACE FUNCTION vert_construction.verify_ks_items_headroom(
                p_company_id uuid,
                p_act_direction text,
                p_item_ids uuid[]
            ) RETURNS void
            LANGUAGE plpgsql
            AS $$
            DECLARE
                rec     record;
                v_base  numeric(18,4);
                v_total numeric(18,4);
            BEGIN
                -- Deterministic ascending PK lock eliminates READ COMMITTED write skew & 40P01 deadlocks
                FOR rec IN
                    SELECT id, estimate_id, qty, approved_co_delta_qty
                      FROM vert_construction.cns_estimate_items
                     WHERE company_id = p_company_id
                       AND id = ANY(p_item_ids)
                     ORDER BY id ASC
                     FOR NO KEY UPDATE
                LOOP
                    -- 1. Every non-null change_order_id MUST be approved on the exact same estimate
                    IF EXISTS (
                        SELECT 1
                          FROM vert_construction.cns_ks_act_lines l
                          JOIN vert_construction.cns_ks_acts a
                            ON a.company_id = l.company_id AND a.id = l.ks_act_id
                          LEFT JOIN vert_construction.cns_change_orders co
                            ON co.company_id = l.company_id AND co.id = l.change_order_id
                         WHERE l.company_id = p_company_id
                           AND l.estimate_item_id = rec.id
                           AND a.act_direction = p_act_direction
                           AND l.change_order_id IS NOT NULL
                           AND a.status IN ('pending_sign', 'signed_locked', 'sent_edo', 'counterparty_signed')
                           AND (co.id IS NULL OR co.status <> 'approved' OR co.estimate_id <> rec.estimate_id)
                    ) THEN
                        RAISE EXCEPTION 'CNS_CHANGE_ORDER_NOT_APPROVED (item %)', rec.id
                            USING ERRCODE = '23514';
                    END IF;

                    -- 2. Base headroom (without CO) & total headroom (base + approved CO deltas)
                    SELECT COALESCE(SUM(l.accepted_qty) FILTER (WHERE l.change_order_id IS NULL), 0),
                           COALESCE(SUM(l.accepted_qty), 0)
                      INTO v_base, v_total
                      FROM vert_construction.cns_ks_act_lines l
                      JOIN vert_construction.cns_ks_acts a
                        ON a.company_id = l.company_id AND a.id = l.ks_act_id
                     WHERE l.company_id = p_company_id
                       AND l.estimate_item_id = rec.id
                       AND a.act_direction = p_act_direction
                       AND a.status IN ('pending_sign', 'signed_locked', 'sent_edo', 'counterparty_signed');

                    IF v_base > rec.qty THEN
                        RAISE EXCEPTION 'CNS_CHANGE_ORDER_REQUIRED (item %: base % > qty %)',
                            rec.id, v_base, rec.qty
                            USING ERRCODE = '23514';
                    END IF;

                    IF v_total > rec.qty + rec.approved_co_delta_qty THEN
                        RAISE EXCEPTION 'CNS_OVERBILLING_LIMIT_EXCEEDED (item %: total % > cap %)',
                            rec.id, v_total, rec.qty + rec.approved_co_delta_qty
                            USING ERRCODE = '23514';
                    END IF;
                END LOOP;
            END;
            $$;

            -- L2-24: BEFORE guard on cns_ks_act_lines:
            --   * Locks parent KS-2 header(s) with `ORDER BY id ASC FOR UPDATE` (strictly stronger
            --     than key-share locks — guarantees conflict with concurrent signing status updates!)
            --   * Makes `id`, `company_id`, and (on pending_sign/locked acts) `ks_act_id` immutable
            --   * Blocks INSERT/UPDATE/DELETE on locked acts
            CREATE OR REPLACE FUNCTION vert_construction.trg_cns_ks_act_lines_before_guard_fn()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_act     vert_construction.cns_ks_acts%ROWTYPE;
                v_old_act vert_construction.cns_ks_acts%ROWTYPE;
                v_new_act vert_construction.cns_ks_acts%ROWTYPE;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    SELECT * INTO v_act
                      FROM vert_construction.cns_ks_acts
                     WHERE company_id = OLD.company_id
                       AND id = OLD.ks_act_id
                     ORDER BY id ASC
                     FOR UPDATE;

                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'CNS_KS_ACT_NOT_FOUND: %', OLD.ks_act_id USING ERRCODE = '23503';
                    END IF;

                    IF v_act.status IN ('signed_locked', 'sent_edo', 'counterparty_signed') THEN
                        RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE: cannot delete line from locked act % (status %)',
                            v_act.id, v_act.status
                            USING ERRCODE = '55000';
                    END IF;

                    RETURN OLD;
                END IF;

                IF TG_OP = 'UPDATE' THEN
                    IF NEW.id IS DISTINCT FROM OLD.id THEN
                        RAISE EXCEPTION 'CNS_KS_LINE_ID_IMMUTABLE: primary key id is immutable'
                            USING ERRCODE = '55000';
                    END IF;

                    IF NEW.company_id IS DISTINCT FROM OLD.company_id THEN
                        RAISE EXCEPTION 'CNS_KS_LINE_COMPANY_IMMUTABLE: cannot move KS act line across companies'
                            USING ERRCODE = '55000';
                    END IF;

                    IF NEW.ks_act_id IS DISTINCT FROM OLD.ks_act_id THEN
                        -- L2-24: Lock BOTH headers in deterministic ascending id order with FOR UPDATE
                        -- (eliminates 40P01 deadlocks AND conflicts with concurrent signing updates!)
                        PERFORM 1
                          FROM vert_construction.cns_ks_acts
                         WHERE company_id = NEW.company_id
                           AND id IN (OLD.ks_act_id, NEW.ks_act_id)
                         ORDER BY id ASC
                         FOR UPDATE;

                        SELECT * INTO v_old_act
                          FROM vert_construction.cns_ks_acts
                         WHERE company_id = OLD.company_id AND id = OLD.ks_act_id;

                        SELECT * INTO v_new_act
                          FROM vert_construction.cns_ks_acts
                         WHERE company_id = NEW.company_id AND id = NEW.ks_act_id;

                        IF v_old_act.id IS NULL OR v_new_act.id IS NULL THEN
                            RAISE EXCEPTION 'CNS_KS_ACT_NOT_FOUND' USING ERRCODE = '23503';
                        END IF;

                        IF v_old_act.status IN ('pending_sign', 'signed_locked', 'sent_edo', 'counterparty_signed') THEN
                            RAISE EXCEPTION 'CNS_KS_LINE_PARENT_IMMUTABLE: ks_act_id is immutable on act % (status %)',
                                v_old_act.id, v_old_act.status
                                USING ERRCODE = '55000';
                        END IF;

                        IF v_new_act.status IN ('signed_locked', 'sent_edo', 'counterparty_signed') THEN
                            RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE: destination act % is locked in status %',
                                v_new_act.id, v_new_act.status
                                USING ERRCODE = '55000';
                        END IF;

                        IF v_old_act.estimate_id IS DISTINCT FROM v_new_act.estimate_id THEN
                            RAISE EXCEPTION 'CNS_KS_LINE_ESTIMATE_MISMATCH: source and destination acts use different estimates'
                                USING ERRCODE = '23514';
                        END IF;

                        RETURN NEW;
                    END IF;
                END IF;

                -- INSERT or same-act UPDATE: lock header FOR UPDATE so concurrent signing cannot race!
                SELECT * INTO v_act
                  FROM vert_construction.cns_ks_acts
                 WHERE company_id = NEW.company_id
                   AND id = NEW.ks_act_id
                 ORDER BY id ASC
                 FOR UPDATE;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'CNS_KS_ACT_NOT_FOUND: %', NEW.ks_act_id USING ERRCODE = '23503';
                END IF;

                IF v_act.status IN ('signed_locked', 'sent_edo', 'counterparty_signed') THEN
                    RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE: act % is locked in status %', v_act.id, v_act.status
                        USING ERRCODE = '55000';
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE OR REPLACE FUNCTION vert_construction.trg_cns_ks_act_lines_after_headroom_fn()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_act      vert_construction.cns_ks_acts%ROWTYPE;
                v_item_ids uuid[];
            BEGIN
                SELECT * INTO v_act
                  FROM vert_construction.cns_ks_acts
                 WHERE company_id = NEW.company_id
                   AND id = NEW.ks_act_id;

                IF v_act.status = 'pending_sign' THEN
                    IF TG_OP = 'UPDATE' AND OLD.estimate_item_id IS DISTINCT FROM NEW.estimate_item_id THEN
                        SELECT array_agg(DISTINCT x ORDER BY x)
                          INTO v_item_ids
                          FROM unnest(ARRAY[OLD.estimate_item_id, NEW.estimate_item_id]) AS x;
                    ELSE
                        v_item_ids := ARRAY[NEW.estimate_item_id];
                    END IF;

                    PERFORM vert_construction.verify_ks_items_headroom(
                        NEW.company_id,
                        v_act.act_direction,
                        v_item_ids
                    );
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER trg_cns_ks_act_lines_before_guard
                BEFORE INSERT OR UPDATE OR DELETE ON vert_construction.cns_ks_act_lines
                FOR EACH ROW
                EXECUTE FUNCTION vert_construction.trg_cns_ks_act_lines_before_guard_fn();

            CREATE TRIGGER trg_cns_ks_act_lines_anti_overbilling
                AFTER INSERT OR UPDATE ON vert_construction.cns_ks_act_lines
                FOR EACH ROW
                EXECUTE FUNCTION vert_construction.trg_cns_ks_act_lines_after_headroom_fn();

            -- L2-24: BEFORE guard on cns_ks_acts:
            --   * Explicit forward-only header state machine (canonical `pending_sign`; blocks reverting locked acts)
            --   * Strict WHOLE-ROW post-signature allowlist (including NEW.id IS DISTINCT FROM OLD.id and all
            --     future columns — ONLY forward status, legal_hold_id/until, updated_at may change!)
            --   * 402-FZ Legal Hold & locked-act DELETE ban
            CREATE OR REPLACE FUNCTION vert_construction.trg_cns_ks_acts_before_guard_fn()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_allowed     boolean := false;
                v_allowed_row vert_construction.cns_ks_acts%ROWTYPE;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.legal_hold_id IS NOT NULL
                       AND (OLD.legal_hold_until IS NULL OR OLD.legal_hold_until > clock_timestamp())
                    THEN
                        RAISE EXCEPTION 'CNS_LEGAL_HOLD_402FZ: cannot delete KS act % under active legal hold', OLD.id
                            USING ERRCODE = '55000';
                    END IF;

                    IF OLD.status IN ('signed_locked', 'sent_edo', 'counterparty_signed') THEN
                        RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE: cannot delete locked KS act % (status %)', OLD.id, OLD.status
                            USING ERRCODE = '55000';
                    END IF;

                    RETURN OLD;
                END IF;

                -- Explicit forward-only header state machine (canonical `pending_sign`)
                IF NEW.status IS DISTINCT FROM OLD.status THEN
                    v_allowed := CASE OLD.status
                        WHEN 'draft'               THEN NEW.status IN ('in_review', 'cancelled')
                        WHEN 'in_review'           THEN NEW.status IN ('pending_sign', 'rejected', 'draft', 'cancelled')
                        WHEN 'rejected'            THEN NEW.status IN ('draft', 'cancelled')
                        WHEN 'pending_sign'        THEN NEW.status IN ('in_review', 'signed_locked', 'rejected', 'cancelled')
                        WHEN 'signed_locked'       THEN NEW.status IN ('sent_edo', 'counterparty_signed')
                        WHEN 'sent_edo'            THEN NEW.status IN ('counterparty_signed')
                        WHEN 'counterparty_signed' THEN false
                        WHEN 'cancelled'           THEN false
                        ELSE false
                    END;

                    IF NOT v_allowed THEN
                        RAISE EXCEPTION 'CNS_KS_ACT_INVALID_TRANSITION: forbidden status transition % -> % on act %',
                            OLD.status, NEW.status, OLD.id
                            USING ERRCODE = '55000';
                    END IF;
                END IF;

                -- L2-24: Whole-row post-signature field allowlist (explicitly covers NEW.id IS DISTINCT FROM OLD.id
                -- and EVERY other column of vert_construction.cns_ks_acts via record comparison!)
                IF OLD.status IN ('signed_locked', 'sent_edo', 'counterparty_signed') THEN
                    IF NEW.id IS DISTINCT FROM OLD.id THEN
                        RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE: primary key id is immutable in status %', OLD.status
                            USING ERRCODE = '55000';
                    END IF;

                    v_allowed_row := OLD;
                    v_allowed_row.status           := NEW.status;
                    v_allowed_row.legal_hold_id    := NEW.legal_hold_id;
                    v_allowed_row.legal_hold_until := NEW.legal_hold_until;
                    v_allowed_row.updated_at       := NEW.updated_at;

                    IF NEW IS DISTINCT FROM v_allowed_row THEN
                        RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE: post-signature fields are locked in status %', OLD.status
                            USING ERRCODE = '55000';
                    END IF;

                    IF OLD.legal_hold_id IS NOT NULL AND NEW.legal_hold_id IS DISTINCT FROM OLD.legal_hold_id THEN
                        RAISE EXCEPTION 'CNS_LEGAL_HOLD_402FZ: cannot clear or replace legal_hold_id on signed act %', OLD.id
                            USING ERRCODE = '55000';
                    END IF;

                    IF OLD.legal_hold_until IS NOT NULL
                       AND (NEW.legal_hold_until IS NULL OR NEW.legal_hold_until < OLD.legal_hold_until)
                    THEN
                        RAISE EXCEPTION 'CNS_LEGAL_HOLD_402FZ: cannot shorten legal_hold_until on signed act %', OLD.id
                            USING ERRCODE = '55000';
                    END IF;
                END IF;

                NEW.updated_at := clock_timestamp();
                RETURN NEW;
            END;
            $$;

            CREATE OR REPLACE FUNCTION vert_construction.trg_cns_ks_acts_after_headroom_fn()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_item_ids uuid[];
            BEGIN
                IF NEW.status IN ('pending_sign', 'signed_locked')
                   AND OLD.status IS DISTINCT FROM NEW.status
                THEN
                    SELECT COALESCE(array_agg(DISTINCT estimate_item_id ORDER BY estimate_item_id), ARRAY[]::uuid[])
                      INTO v_item_ids
                      FROM vert_construction.cns_ks_act_lines
                     WHERE company_id = NEW.company_id AND ks_act_id = NEW.id;

                    IF cardinality(v_item_ids) > 0 THEN
                        PERFORM vert_construction.verify_ks_items_headroom(
                            NEW.company_id,
                            NEW.act_direction,
                            v_item_ids
                        );
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER trg_cns_ks_acts_before_guard
                BEFORE UPDATE OR DELETE ON vert_construction.cns_ks_acts
                FOR EACH ROW
                EXECUTE FUNCTION vert_construction.trg_cns_ks_acts_before_guard_fn();

            CREATE TRIGGER trg_cns_ks_acts_status_anti_overbilling
                AFTER UPDATE OF status ON vert_construction.cns_ks_acts
                FOR EACH ROW
                EXECUTE FUNCTION vert_construction.trg_cns_ks_acts_after_headroom_fn();
        SQL);

        // 2.8 vert_construction.cns_external_submissions (L2-35: 17th physical table; Proxyma atomic claim)
        $schema->create('vert_construction.cns_external_submissions', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('object_id');
            $table->string('target_entity_type', 32);
            $table->uuid('target_entity_id');
            $table->string('provider_code', 32);
            $table->string('idempotency_key', 96);
            $table->char('payload_sha256', 64);
            $table->text('signature_blob_ref')->nullable();
            $table->text('pxm_endpoint_key')->nullable();
            $table->uuid('pxm_operation_id')->nullable(); // Claimed atomically via ai_pxm.claim_send_locked_v1()
            $table->uuid('pxm_permit_id')->nullable();
            $table->string('status', 32)->default('draft');
            $table->uuid('submitted_by');
            $table->timestampTz('submitted_at')->nullable();
            $table->text('last_error_code')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['company_id', 'id'], 'uq_cns_ext_subs_company_id');
            $table->unique(['company_id', 'idempotency_key'], 'uq_cns_ext_subs_idempotency');
            $table->index(['company_id', 'object_id', 'status'], 'idx_cns_ext_subs_object_status');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE vert_construction.cns_external_submissions
                ADD CONSTRAINT fk_cns_ext_subs_object
                    FOREIGN KEY (company_id, object_id)
                    REFERENCES vert_construction.cns_objects (company_id, id)
                    ON DELETE RESTRICT,
                ADD CONSTRAINT chk_cns_ext_subs_target_type
                    CHECK (target_entity_type IN ('estimate', 'ks_act', 'change_order', 'work_order')),
                ADD CONSTRAINT chk_cns_ext_subs_provider
                    CHECK (provider_code IN ('gge_ecpe', 'diadoc', 'sbis', 'eis_44fz', 'portal_webhook')),
                ADD CONSTRAINT chk_cns_ext_subs_payload_sha256
                    CHECK (payload_sha256 ~ '^[0-9a-f]{64}$'),
                ADD CONSTRAINT chk_cns_ext_subs_status
                    CHECK (status IN (
                        'draft', 'queued', 'claiming_permit', 'submitting', 'submitted',
                        'accepted', 'rejected', 'failed_retryable', 'failed_terminal',
                        'unknown_reconcile', 'cancelled'
                    ));
        SQL);

        // =====================================================================
        // 3. ENABLE + FORCE RLS (L2-01 Outer ::uuid[] Cast, L2-06 4-Policy Template A,
        //    L2-07 & L2-08 & L2-35 Fail-Closed Command-Specific `AS RESTRICTIVE`
        //    Subcontractor Policies Across ALL 17 Physical `vert_construction.cns_*` Tables!)
        // =====================================================================
        $db->unprepared(<<<'SQL'
            -- 3.1 Command-Specific 4-Policy Template A on all `office_ops` (6) and ALL 17 `vert_construction` tables
            DO $$
            DECLARE
                v_pair text[];
                v_sch  text;
                v_tbl  text;
            BEGIN
                FOREACH v_pair SLICE 1 IN ARRAY ARRAY[
                    ARRAY['office_ops',        'cal_calendars'],
                    ARRAY['office_ops',        'cal_resources'],
                    ARRAY['office_ops',        'cal_events'],
                    ARRAY['office_ops',        'cal_resource_bookings'],
                    ARRAY['office_ops',        'att_absences'],
                    ARRAY['office_ops',        'att_tenant_compliance_settings'],
                    ARRAY['vert_construction', 'cns_objects'],
                    ARRAY['vert_construction', 'cns_wbs_nodes'],
                    ARRAY['vert_construction', 'cns_intercompany_contracts'],
                    ARRAY['vert_construction', 'cns_subcontractor_access'],
                    ARRAY['vert_construction', 'cns_estimates'],
                    ARRAY['vert_construction', 'cns_estimate_sections'],
                    ARRAY['vert_construction', 'cns_estimate_items'],
                    ARRAY['vert_construction', 'cns_estimate_resources'],
                    ARRAY['vert_construction', 'cns_estimate_coefficients'],
                    ARRAY['vert_construction', 'cns_change_orders'],
                    ARRAY['vert_construction', 'cns_requests'],
                    ARRAY['vert_construction', 'cns_request_items'],
                    ARRAY['vert_construction', 'cns_work_orders'],
                    ARRAY['vert_construction', 'cns_works'],
                    ARRAY['vert_construction', 'cns_ks_acts'],
                    ARRAY['vert_construction', 'cns_ks_act_lines'],
                    ARRAY['vert_construction', 'cns_external_submissions']
                ] LOOP
                    v_sch := v_pair[1];
                    v_tbl := v_pair[2];

                    EXECUTE format('ALTER TABLE %I.%I ENABLE ROW LEVEL SECURITY', v_sch, v_tbl);
                    EXECUTE format('ALTER TABLE %I.%I FORCE  ROW LEVEL SECURITY', v_sch, v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON %I.%I
                            AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                            USING (
                                company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_select', v_sch, v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON %I.%I
                            AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                            WITH CHECK (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_insert', v_sch, v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON %I.%I
                            AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                            USING (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                            WITH CHECK (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_update', v_sch, v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON %I.%I
                            AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                            USING (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_delete', v_sch, v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON %I.%I
                            AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_sch, v_tbl);
                END LOOP;
            END;
            $$;

            -- 3.2 L2-07, L2-08 & L2-35: Fail-Closed Command-Specific RESTRICTIVE Subcontractor Policies (ADR-068)
            --     * Positive allowlist of valid `flexcrm.active_role_slug` values (+ non-null `flexcrm.active_role_id`)
            --       so missing, empty, OR unknown nonempty slugs ALWAYS fail closed on BOTH reads AND writes!
            --     * Command-specific FOR SELECT / FOR INSERT / FOR UPDATE / FOR DELETE across ALL 17 `cns_*` tables!
            --
            --     (a) All 11 sensitive GC commercial tables -> HARD DENY ALL (S/I/U/D) for subcontractor OR missing/unknown role
            DO $$
            DECLARE
                v_tbl text;
                v_internal_role_expr text := $expr$
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IS NOT NULL
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                        'company_owner', 'company_admin', 'department_head', 'employee',
                        'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                        'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                        'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                    )
                $expr$;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY[
                    'cns_wbs_nodes',
                    'cns_intercompany_contracts',
                    'cns_estimates',
                    'cns_estimate_sections',
                    'cns_estimate_items',
                    'cns_estimate_resources',
                    'cns_estimate_coefficients',
                    'cns_change_orders',
                    'cns_requests',
                    'cns_request_items',
                    'cns_external_submissions'
                ] LOOP
                    EXECUTE format(
                        'CREATE POLICY %I ON vert_construction.%I AS RESTRICTIVE FOR SELECT TO crm_core_runtime, crm_core_worker USING (%s)',
                        'p_restrict_subcon_deny_' || v_tbl || '_select', v_tbl, v_internal_role_expr
                    );
                    EXECUTE format(
                        'CREATE POLICY %I ON vert_construction.%I AS RESTRICTIVE FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK (%s)',
                        'p_restrict_subcon_deny_' || v_tbl || '_insert', v_tbl, v_internal_role_expr
                    );
                    EXECUTE format(
                        'CREATE POLICY %I ON vert_construction.%I AS RESTRICTIVE FOR UPDATE TO crm_core_runtime, crm_core_worker USING (%s) WITH CHECK (%s)',
                        'p_restrict_subcon_deny_' || v_tbl || '_update', v_tbl, v_internal_role_expr, v_internal_role_expr
                    );
                    EXECUTE format(
                        'CREATE POLICY %I ON vert_construction.%I AS RESTRICTIVE FOR DELETE TO crm_core_runtime, crm_core_worker USING (CASE WHEN (SELECT NULLIF(pg_catalog.current_setting(''flexcrm.active_role_slug'', true), '''')) = ''cns_subcontractor_viewer'' THEN false ELSE (%s) END)',
                        'p_restrict_subcon_deny_' || v_tbl || '_delete', v_tbl, v_internal_role_expr
                    );
                END LOOP;
            END;
            $$;

            --     (b) cns_subcontractor_access: subcontractor SELECT-only on own active grants (0 INSERT/UPDATE/DELETE)
            CREATE POLICY p_restrict_subcon_self_access_select ON vert_construction.cns_subcontractor_access
                AS RESTRICTIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                        AND revoked_at IS NULL
                        AND (expires_at IS NULL OR expires_at > clock_timestamp())
                    )
                );

            CREATE POLICY p_restrict_subcon_self_access_insert ON vert_construction.cns_subcontractor_access
                AS RESTRICTIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                        'company_owner', 'company_admin', 'department_head', 'employee',
                        'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                        'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                        'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                    )
                );

            CREATE POLICY p_restrict_subcon_self_access_update ON vert_construction.cns_subcontractor_access
                AS RESTRICTIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                        'company_owner', 'company_admin', 'department_head', 'employee',
                        'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                        'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                        'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                    )
                )
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                        'company_owner', 'company_admin', 'department_head', 'employee',
                        'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                        'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                        'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                    )
                );

            CREATE POLICY p_restrict_subcon_self_access_delete ON vert_construction.cns_subcontractor_access
                AS RESTRICTIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    CASE
                        WHEN (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                            THEN false
                        ELSE (
                            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                            AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                                'company_owner', 'company_admin', 'department_head', 'employee',
                                'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                                'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                                'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                            )
                        )
                    END
                );

            --     (c) cns_objects: subcontractor SELECT-only on granted objects (0 INSERT/UPDATE/DELETE)
            CREATE POLICY p_restrict_subcon_objects_select ON vert_construction.cns_objects
                AS RESTRICTIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND EXISTS (
                            SELECT 1
                              FROM vert_construction.cns_subcontractor_access sa
                             WHERE sa.company_id = cns_objects.company_id
                               AND sa.object_id = cns_objects.id
                               AND sa.contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                               AND sa.revoked_at IS NULL
                               AND (sa.expires_at IS NULL OR sa.expires_at > clock_timestamp())
                        )
                    )
                );

            CREATE POLICY p_restrict_subcon_objects_insert ON vert_construction.cns_objects
                AS RESTRICTIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                        'company_owner', 'company_admin', 'department_head', 'employee',
                        'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                        'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                        'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                    )
                );

            CREATE POLICY p_restrict_subcon_objects_update ON vert_construction.cns_objects
                AS RESTRICTIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                        'company_owner', 'company_admin', 'department_head', 'employee',
                        'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                        'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                        'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                    )
                )
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                        'company_owner', 'company_admin', 'department_head', 'employee',
                        'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                        'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                        'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                    )
                );

            CREATE POLICY p_restrict_subcon_objects_delete ON vert_construction.cns_objects
                AS RESTRICTIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    CASE
                        WHEN (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                            THEN false
                        ELSE (
                            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                            AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                                'company_owner', 'company_admin', 'department_head', 'employee',
                                'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                                'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                                'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                            )
                        )
                    END
                );

            --     (d) cns_work_orders: subcontractor SELECT-only on own assigned WOs (0 INSERT/UPDATE/DELETE)
            CREATE POLICY p_restrict_subcon_work_orders_select ON vert_construction.cns_work_orders
                AS RESTRICTIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                        AND EXISTS (
                            SELECT 1
                              FROM vert_construction.cns_subcontractor_access sa
                             WHERE sa.company_id = cns_work_orders.company_id
                               AND sa.work_order_id = cns_work_orders.id
                               AND sa.contractor_crm_company_id = cns_work_orders.contractor_crm_company_id
                               AND sa.revoked_at IS NULL
                               AND (sa.expires_at IS NULL OR sa.expires_at > clock_timestamp())
                        )
                    )
                );

            CREATE POLICY p_restrict_subcon_work_orders_insert ON vert_construction.cns_work_orders
                AS RESTRICTIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                        'company_owner', 'company_admin', 'department_head', 'employee',
                        'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                        'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                        'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                    )
                );

            CREATE POLICY p_restrict_subcon_work_orders_update ON vert_construction.cns_work_orders
                AS RESTRICTIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                        'company_owner', 'company_admin', 'department_head', 'employee',
                        'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                        'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                        'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                    )
                )
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                        'company_owner', 'company_admin', 'department_head', 'employee',
                        'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                        'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                        'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                    )
                );

            CREATE POLICY p_restrict_subcon_work_orders_delete ON vert_construction.cns_work_orders
                AS RESTRICTIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    CASE
                        WHEN (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                            THEN false
                        ELSE (
                            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                            AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                                'company_owner', 'company_admin', 'department_head', 'employee',
                                'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                                'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                                'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                            )
                        )
                    END
                );

            --     (e) cns_works (KS-6a): command-specific SELECT/INSERT/UPDATE/DELETE
            --         (subcontractor SELECT own WO; INSERT/UPDATE own WO in qc_status = 'logged' with ks6a/ks2 scope; 0 DELETE!)
            CREATE POLICY p_restrict_subcon_works_select ON vert_construction.cns_works
                AS RESTRICTIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                        AND EXISTS (
                            SELECT 1
                              FROM vert_construction.cns_subcontractor_access sa
                             WHERE sa.company_id = cns_works.company_id
                               AND sa.work_order_id = cns_works.work_order_id
                               AND sa.contractor_crm_company_id = cns_works.contractor_crm_company_id
                               AND sa.revoked_at IS NULL
                               AND (sa.expires_at IS NULL OR sa.expires_at > clock_timestamp())
                        )
                    )
                );

            CREATE POLICY p_restrict_subcon_works_insert ON vert_construction.cns_works
                AS RESTRICTIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                        AND qc_status = 'logged'
                        AND EXISTS (
                            SELECT 1
                              FROM vert_construction.cns_subcontractor_access sa
                             WHERE sa.company_id = cns_works.company_id
                               AND sa.work_order_id = cns_works.work_order_id
                               AND sa.contractor_crm_company_id = cns_works.contractor_crm_company_id
                               AND sa.access_scope IN ('work_order_ks6a_log', 'work_order_ks2_submit')
                               AND sa.revoked_at IS NULL
                               AND (sa.expires_at IS NULL OR sa.expires_at > clock_timestamp())
                        )
                    )
                );

            CREATE POLICY p_restrict_subcon_works_update ON vert_construction.cns_works
                AS RESTRICTIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                        AND qc_status = 'logged'
                        AND EXISTS (
                            SELECT 1
                              FROM vert_construction.cns_subcontractor_access sa
                             WHERE sa.company_id = cns_works.company_id
                               AND sa.work_order_id = cns_works.work_order_id
                               AND sa.contractor_crm_company_id = cns_works.contractor_crm_company_id
                               AND sa.access_scope IN ('work_order_ks6a_log', 'work_order_ks2_submit')
                               AND sa.revoked_at IS NULL
                               AND (sa.expires_at IS NULL OR sa.expires_at > clock_timestamp())
                        )
                    )
                )
                WITH CHECK (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                        AND qc_status = 'logged'
                        AND EXISTS (
                            SELECT 1
                              FROM vert_construction.cns_subcontractor_access sa
                             WHERE sa.company_id = cns_works.company_id
                               AND sa.work_order_id = cns_works.work_order_id
                               AND sa.contractor_crm_company_id = cns_works.contractor_crm_company_id
                               AND sa.access_scope IN ('work_order_ks6a_log', 'work_order_ks2_submit')
                               AND sa.revoked_at IS NULL
                               AND (sa.expires_at IS NULL OR sa.expires_at > clock_timestamp())
                        )
                    )
                );

            CREATE POLICY p_restrict_subcon_works_delete ON vert_construction.cns_works
                AS RESTRICTIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    CASE
                        WHEN (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                            THEN false
                        ELSE (
                            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                            AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                                'company_owner', 'company_admin', 'department_head', 'employee',
                                'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                                'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                                'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                            )
                        )
                    END
                );

            --     (f) cns_ks_acts: command-specific SELECT/INSERT/UPDATE/DELETE (0 DELETE for subcontractor; fail-closed)
            CREATE POLICY p_restrict_subcon_ks_acts_select ON vert_construction.cns_ks_acts
                AS RESTRICTIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                        AND act_direction IN ('subcontract_inbound', 'subcontract_outbound')
                    )
                );

            CREATE POLICY p_restrict_subcon_ks_acts_insert ON vert_construction.cns_ks_acts
                AS RESTRICTIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                        AND act_direction IN ('subcontract_inbound', 'subcontract_outbound')
                        AND status IN ('draft', 'in_review')
                    )
                );

            CREATE POLICY p_restrict_subcon_ks_acts_update ON vert_construction.cns_ks_acts
                AS RESTRICTIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                        AND act_direction IN ('subcontract_inbound', 'subcontract_outbound')
                        AND status IN ('draft', 'in_review')
                    )
                )
                WITH CHECK (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                        AND act_direction IN ('subcontract_inbound', 'subcontract_outbound')
                        AND status IN ('draft', 'in_review')
                    )
                );

            CREATE POLICY p_restrict_subcon_ks_acts_delete ON vert_construction.cns_ks_acts
                AS RESTRICTIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    CASE
                        WHEN (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                            THEN false
                        ELSE (
                            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                            AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                                'company_owner', 'company_admin', 'department_head', 'employee',
                                'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                                'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                                'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                            )
                        )
                    END
                );

            --     (g) cns_ks_act_lines: command-specific SELECT/INSERT/UPDATE/DELETE (0 DELETE for subcontractor; fail-closed)
            CREATE POLICY p_restrict_subcon_ks_act_lines_select ON vert_construction.cns_ks_act_lines
                AS RESTRICTIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND EXISTS (
                            SELECT 1
                              FROM vert_construction.cns_ks_acts a
                             WHERE a.company_id = cns_ks_act_lines.company_id
                               AND a.id = cns_ks_act_lines.ks_act_id
                               AND a.contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                               AND a.act_direction IN ('subcontract_inbound', 'subcontract_outbound')
                        )
                    )
                );

            CREATE POLICY p_restrict_subcon_ks_act_lines_insert ON vert_construction.cns_ks_act_lines
                AS RESTRICTIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND EXISTS (
                            SELECT 1
                              FROM vert_construction.cns_ks_acts a
                             WHERE a.company_id = cns_ks_act_lines.company_id
                               AND a.id = cns_ks_act_lines.ks_act_id
                               AND a.contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                               AND a.act_direction IN ('subcontract_inbound', 'subcontract_outbound')
                               AND a.status IN ('draft', 'in_review')
                        )
                    )
                );

            CREATE POLICY p_restrict_subcon_ks_act_lines_update ON vert_construction.cns_ks_act_lines
                AS RESTRICTIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND EXISTS (
                            SELECT 1
                              FROM vert_construction.cns_ks_acts a
                             WHERE a.company_id = cns_ks_act_lines.company_id
                               AND a.id = cns_ks_act_lines.ks_act_id
                               AND a.contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                               AND a.act_direction IN ('subcontract_inbound', 'subcontract_outbound')
                               AND a.status IN ('draft', 'in_review')
                        )
                    )
                )
                WITH CHECK (
                    (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                            'company_owner', 'company_admin', 'department_head', 'employee',
                            'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                            'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                            'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                        )
                    )
                    OR (
                        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                        AND EXISTS (
                            SELECT 1
                              FROM vert_construction.cns_ks_acts a
                             WHERE a.company_id = cns_ks_act_lines.company_id
                               AND a.id = cns_ks_act_lines.ks_act_id
                               AND a.contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                               AND a.act_direction IN ('subcontract_inbound', 'subcontract_outbound')
                               AND a.status IN ('draft', 'in_review')
                        )
                    )
                );

            CREATE POLICY p_restrict_subcon_ks_act_lines_delete ON vert_construction.cns_ks_act_lines
                AS RESTRICTIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    CASE
                        WHEN (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) = 'cns_subcontractor_viewer'
                            THEN false
                        ELSE (
                            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                            AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')) IN (
                                'company_owner', 'company_admin', 'department_head', 'employee',
                                'accountant', 'sales_manager', 'external_auditor', 'ai_agent_service',
                                'cns_project_director', 'cns_foreman', 'cns_pto_engineer',
                                'cns_estimator', 'cns_procurement', 'cns_internal_custom'
                            )
                        )
                    END
                );

            -- Least-privilege grants (ZERO TRUNCATE to runtime/worker; L2-37 full archiver/replicator reads)
            REVOKE ALL ON ALL TABLES IN SCHEMA office_ops, vert_construction FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA office_ops, vert_construction
                TO crm_core_runtime, crm_core_worker;
            REVOKE TRUNCATE ON ALL TABLES IN SCHEMA office_ops, vert_construction
                FROM crm_core_runtime, crm_core_worker;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA office_ops, vert_construction
                TO crm_core_runtime, crm_core_worker;

            -- L2-37: Archiver & logical replicator read grants + future objects (owner AND migrator)
            GRANT SELECT ON ALL TABLES IN SCHEMA office_ops, vert_construction
                TO flexcrm_archiver, flexcrm_replicator;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA office_ops, vert_construction
                TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA office_ops, vert_construction
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA office_ops, vert_construction
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA office_ops, vert_construction
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA office_ops, vert_construction
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
        SQL);
    }

    public function down(): void
    {
        $conn = $this->getConnection() ?? (string) config('database.default');
        $this->assertDisposableDownAllowed($conn);

        $db = DB::connection($conn);
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS vert_construction.cns_external_submissions;
            DROP TABLE IF EXISTS vert_construction.cns_ks_act_lines;
            DROP TABLE IF EXISTS vert_construction.cns_ks_acts;
            DROP TABLE IF EXISTS vert_construction.cns_works;
            DROP TABLE IF EXISTS vert_construction.cns_subcontractor_access;
            DROP TABLE IF EXISTS vert_construction.cns_work_orders;
            DROP TABLE IF EXISTS vert_construction.cns_request_items;
            DROP TABLE IF EXISTS vert_construction.cns_requests;
            DROP TABLE IF EXISTS vert_construction.cns_change_orders;
            DROP TABLE IF EXISTS vert_construction.cns_estimate_coefficients;
            DROP TABLE IF EXISTS vert_construction.cns_estimate_resources;
            DROP TABLE IF EXISTS vert_construction.cns_estimate_items;
            DROP TABLE IF EXISTS vert_construction.cns_estimate_sections;
            DROP TABLE IF EXISTS vert_construction.cns_estimates;
            DROP TABLE IF EXISTS vert_construction.cns_intercompany_contracts;
            DROP TABLE IF EXISTS vert_construction.cns_wbs_nodes;
            DROP TABLE IF EXISTS vert_construction.cns_objects;

            DROP FUNCTION IF EXISTS vert_construction.trg_cns_ks_acts_after_headroom_fn();
            DROP FUNCTION IF EXISTS vert_construction.trg_cns_ks_acts_before_guard_fn();
            DROP FUNCTION IF EXISTS vert_construction.trg_cns_ks_act_lines_after_headroom_fn();
            DROP FUNCTION IF EXISTS vert_construction.trg_cns_ks_act_lines_before_guard_fn();
            DROP FUNCTION IF EXISTS vert_construction.verify_ks_items_headroom(uuid, text, uuid[]);

            DROP TABLE IF EXISTS office_ops.att_tenant_compliance_settings;
            DROP TABLE IF EXISTS office_ops.att_absences;
            DROP TABLE IF EXISTS office_ops.cal_resource_bookings;
            DROP TABLE IF EXISTS office_ops.cal_events;
            DROP TABLE IF EXISTS office_ops.cal_resources;
            DROP TABLE IF EXISTS office_ops.cal_calendars;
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
