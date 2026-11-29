<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reference Laravel 13.44+ Migration (Tenant DB `acc_<hex>` — Schema `crm`).
 *
 * Scope:
 *  - Hybrid RU Counterparties (`crm_companies`, `crm_company_requisites`, `crm_company_bank_accounts`)
 *    with non-unique INN/KPP/OGRN/phone (H3) and 3 parent `company_id`-sync triggers closing PG
 *    `MATCH SIMPLE` NULL bypass.
 *  - `crm_deals` (`bigint` minor money, zero `float`, RU 22% VAT 425-FZ, locked FX `#39`/`#41`,
 *    Split/Template A + `crm_entity_shares` `FOR SELECT` RLS predicate).
 *  - Multi-entity `crm_stage_history` (`request|lead|deal`).
 *  - Universal `crm_relation_defs` / `crm_relations` with deterministic `COLLATE "C"`.
 *  - `crm_activities` with Bookmark `Q29` partial unique index on `(company_id, (email_meta->>'message_id'))`.
 *  - Monthly range-partitioned `crm_timeline` + `crm_timeline_targets` WITHOUT `DEFAULT` (`V8`)
 *    + `crm.ensure_timeline_partition(date)` factory enabling `ENABLE + FORCE RLS` per child partition.
 *  - Zero cross-schema SQL FKs (`V3`); zero grants to `comms_social_runtime` (Safety `#8`).
 *
 * @see plan/specs/ddl/03-crm-tasks-processes.md
 * @see plan/decisions/05-crm-tasks-processes.md (ADR-035..ADR-039)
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

            CREATE SCHEMA IF NOT EXISTS crm AUTHORIZATION crm_core_owner;
            REVOKE ALL ON SCHEMA crm FROM PUBLIC;
            GRANT USAGE ON SCHEMA crm
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator,
                   flexcrm_archiver, flexcrm_replicator;

            -- 64-bit MD5 slice advisory key (avoids 32-bit hashtext() collision rate; PgBouncer-safe with *_xact_lock)
            CREATE OR REPLACE FUNCTION crm.advisory_key(p_ns text, p_key text)
            RETURNS bigint
            LANGUAGE sql
            IMMUTABLE
            STRICT
            PARALLEL SAFE
            AS $$
                SELECT ('x' || substr(md5(p_ns || ':' || p_key), 1, 16))::bit(64)::bigint;
            $$;
        SQL);

        // =====================================================================
        // 1. Nullable-company_id Master/Template Tables (Split Template B RLS)
        // =====================================================================

        // 1.1 crm.crm_sources
        $schema->create('crm.crm_sources', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id')->nullable();
            $table->string('code', 64);
            $table->string('name', 120);
            $table->string('channel_category', 32);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('archived_at')->nullable();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_sources
                ADD CONSTRAINT chk_crm_sources_category
                    CHECK (channel_category IN (
                        'web_form', 'widget', 'email', 'messenger', 'telephony',
                        'api', 'internal', 'vertical', 'manual', 'other'
                    ));

            CREATE UNIQUE INDEX uq_crm_sources_code_active
                ON crm.crm_sources (company_id, code) NULLS NOT DISTINCT
                WHERE archived_at IS NULL;
        SQL);

        // 1.2 crm.crm_lost_reasons
        $schema->create('crm.crm_lost_reasons', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id')->nullable();
            $table->string('entity_scope', 16)->default('all');
            $table->string('code', 64);
            $table->string('name', 160);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('archived_at')->nullable();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_lost_reasons
                ADD CONSTRAINT chk_crm_lost_reasons_scope
                    CHECK (entity_scope IN ('all', 'request', 'lead', 'deal'));

            CREATE UNIQUE INDEX uq_crm_lost_reasons_code_active
                ON crm.crm_lost_reasons (company_id, entity_scope, code) NULLS NOT DISTINCT
                WHERE archived_at IS NULL;
        SQL);

        // 1.3 crm.crm_pipelines
        $schema->create('crm.crm_pipelines', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id')->nullable();
            $table->string('entity_type', 16);
            $table->string('code', 64);
            $table->string('name', 160);
            $table->boolean('is_default')->default(false);
            $table->string('transition_mode', 24)->default('free');
            $table->boolean('allow_reopen')->default(false);
            $table->char('default_currency', 3)->default('RUB');
            $table->integer('sort_order')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('archived_at')->nullable();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_pipelines
                ADD CONSTRAINT chk_crm_pipelines_entity_type
                    CHECK (entity_type IN ('request', 'lead', 'deal', 'both')),
                ADD CONSTRAINT chk_crm_pipelines_transition_mode
                    CHECK (transition_mode IN ('free', 'sequential_forward', 'strict_graph'));

            CREATE UNIQUE INDEX uq_crm_pipelines_code_active
                ON crm.crm_pipelines (company_id, entity_type, code) NULLS NOT DISTINCT
                WHERE archived_at IS NULL;

            CREATE UNIQUE INDEX uq_crm_pipelines_default_active
                ON crm.crm_pipelines (company_id, entity_type) NULLS NOT DISTINCT
                WHERE is_default = true AND archived_at IS NULL;
        SQL);

        // 1.4 crm.crm_stages (+ parent company_id sync trigger)
        $schema->create('crm.crm_stages', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id')->nullable();
            $table->uuid('pipeline_id');
            $table->string('code', 64);
            $table->string('name', 160);
            $table->string('semantics', 16)->default('open');
            $table->smallInteger('win_probability')->default(0);
            $table->string('default_forecast_category', 16)->default('pipeline');
            $table->boolean('rotten_enabled')->default(false);
            $table->string('rotten_mode', 24)->default('stage_dwell');
            $table->integer('rotten_after_business_hours')->nullable();
            $table->integer('max_stage_dwell_business_hours')->nullable();
            $table->jsonb('gate_config')->default(DB::raw("'{}'::jsonb"));
            $table->integer('sort_order')->default(0);
            $table->char('color_hex', 7)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('archived_at')->nullable();

            $table->foreign('pipeline_id', 'fk_crm_stages_pipeline')
                ->references('id')->on('crm.crm_pipelines')->restrictOnDelete();
            $table->index(['company_id', 'pipeline_id', 'sort_order'], 'idx_crm_stages_order');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_stages
                ADD COLUMN allowed_next_stage_ids uuid[] NULL,
                ADD CONSTRAINT chk_crm_stages_semantics
                    CHECK (semantics IN ('open', 'won', 'lost')),
                ADD CONSTRAINT chk_crm_stages_probability
                    CHECK (win_probability BETWEEN 0 AND 100),
                ADD CONSTRAINT chk_crm_stages_terminal_defaults
                    CHECK (
                        (semantics = 'open')
                        OR (semantics = 'won'  AND win_probability = 100 AND default_forecast_category = 'closed_won')
                        OR (semantics = 'lost' AND win_probability = 0   AND default_forecast_category = 'omitted')
                    ),
                ADD CONSTRAINT chk_crm_stages_rotten_mode
                    CHECK (rotten_mode IN ('stage_dwell', 'no_activity', 'combined'));

            CREATE UNIQUE INDEX uq_crm_stages_pipeline_code_active
                ON crm.crm_stages (pipeline_id, code)
                WHERE archived_at IS NULL;
        SQL);

        // =====================================================================
        // 2. Hybrid RU Counterparty Model (crm_companies, crm_company_requisites,
        //    crm_company_bank_accounts) — Non-Unique INN/KPP/OGRN/Phone (H3)
        // =====================================================================

        // 2.1 crm.crm_companies
        $schema->create('crm.crm_companies', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id')->nullable(); // NULL iff is_holding_master = true
            $table->boolean('is_holding_master')->default(false);
            $table->uuid('parent_company_id')->nullable();
            $table->uuid('root_company_id')->nullable();
            $table->string('entity_kind', 16)->default('rf_org');
            $table->string('name', 320);
            $table->string('normalized_name', 320);
            $table->string('inn', 12)->nullable();  // H3: NO global UNIQUE
            $table->string('kpp', 9)->nullable();   // H3: NO global UNIQUE; FNS SPPUNO allows A-Z pos 5-6
            $table->string('ogrn', 15)->nullable(); // H3: NO global UNIQUE
            $table->string('foreign_tax_id', 64)->nullable();
            $table->char('country_iso2', 2)->default('RU');
            $table->string('domain_root', 255)->nullable();
            $table->string('primary_phone', 64)->nullable(); // H3: NO global UNIQUE
            $table->string('primary_email', 255)->nullable();
            $table->string('industry_code', 32)->nullable();
            $table->uuid('owner_id')->nullable();
            $table->uuid('owner_department_id')->nullable();
            $table->uuid('holding_counterparty_key')->nullable();
            $table->jsonb('custom_fields')->default(DB::raw("'{}'::jsonb"));
            $table->uuid('merged_into_id')->nullable();
            $table->integer('version')->default(1);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('archived_at')->nullable();

            $table->foreign('parent_company_id', 'fk_crm_companies_parent')
                ->references('id')->on('crm.crm_companies')->nullOnDelete();
            $table->foreign('root_company_id', 'fk_crm_companies_root')
                ->references('id')->on('crm.crm_companies')->nullOnDelete();
            $table->foreign('merged_into_id', 'fk_crm_companies_merged_into')
                ->references('id')->on('crm.crm_companies')->restrictOnDelete();

            $table->index(['company_id', 'inn'], 'idx_crm_companies_inn');
            $table->index(['company_id', 'inn', 'kpp'], 'idx_crm_companies_inn_kpp');
            $table->index(['company_id', 'owner_id', 'updated_at'], 'idx_crm_companies_owner');
            $table->index(['company_id', 'owner_department_id', 'updated_at'], 'idx_crm_companies_dept');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_companies
                SET (autovacuum_parallel_workers = 2);

            ALTER TABLE crm.crm_companies
                ADD COLUMN hierarchy_path ext.ltree NULL,
                ADD CONSTRAINT chk_crm_companies_holding_master
                    CHECK ((is_holding_master AND company_id IS NULL) OR (NOT is_holding_master AND company_id IS NOT NULL)),
                ADD CONSTRAINT chk_crm_companies_kind
                    CHECK (entity_kind IN ('rf_org', 'rf_ip', 'foreign', 'individual', 'other')),
                ADD CONSTRAINT chk_crm_companies_kpp
                    CHECK (kpp IS NULL OR kpp ~ '^[0-9]{4}[0-9A-Z]{2}[0-9]{3}$'),
                ADD CONSTRAINT chk_crm_companies_no_self_links
                    CHECK (
                        (parent_company_id IS NULL OR parent_company_id <> id)
                        AND (merged_into_id IS NULL OR merged_into_id <> id)
                    );

            CREATE INDEX idx_crm_companies_hierarchy_gist
                ON crm.crm_companies USING gist (hierarchy_path ext.gist_ltree_ops(siglen=64));

            CREATE INDEX idx_crm_companies_name_trgm
                ON crm.crm_companies USING gin (normalized_name ext.gin_trgm_ops)
                WITH (fastupdate = on, gin_pending_list_limit = 512);
        SQL);

        // 2.2 crm.crm_company_requisites (+ parent company_id sync trigger)
        $schema->create('crm.crm_company_requisites', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id')->nullable();
            $table->uuid('crm_company_id');
            $table->string('preset_type', 16)->default('rf_org');
            $table->string('label', 160);
            $table->string('full_legal_name', 512);
            $table->string('short_legal_name', 256)->nullable();
            $table->string('inn', 12)->nullable();
            $table->string('kpp', 9)->nullable();
            $table->string('ogrn', 15)->nullable();
            $table->string('okpo', 14)->nullable();
            $table->string('tax_regime', 24)->default('osno');
            $table->string('default_vat_rate_code', 16)->default('vat_22'); // 425-FZ RU 2026 default
            $table->string('edo_operator_code', 16)->nullable();
            $table->string('edo_participant_id', 64)->nullable();
            $table->jsonb('legal_address')->default(DB::raw("'{}'::jsonb"));  // FIAS/GAR JSONB (0 OSM #43)
            $table->jsonb('actual_address')->default(DB::raw("'{}'::jsonb"));
            $table->jsonb('postal_address')->default(DB::raw("'{}'::jsonb"));
            $table->string('signer_full_name', 255)->nullable();
            $table->string('signer_position', 160)->nullable();
            $table->string('signer_basis', 160)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('archived_at')->nullable();

            $table->foreign('crm_company_id', 'fk_crm_company_req_company')
                ->references('id')->on('crm.crm_companies')->cascadeOnDelete();
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_company_requisites
                ADD CONSTRAINT chk_crm_req_preset
                    CHECK (preset_type IN ('rf_org', 'rf_ip', 'foreign')),
                ADD CONSTRAINT chk_crm_req_kpp
                    CHECK (kpp IS NULL OR kpp ~ '^[0-9]{4}[0-9A-Z]{2}[0-9]{3}$'),
                ADD CONSTRAINT chk_crm_req_tax_regime
                    CHECK (tax_regime IN ('osno', 'usn_22', 'usn_10', 'usn_7', 'usn_5', 'usn_exempt', 'npd', 'ausn', 'foreign')),
                ADD CONSTRAINT chk_crm_req_vat_rate
                    CHECK (default_vat_rate_code IN ('vat_22', 'vat_10', 'vat_7', 'vat_5', 'vat_0', 'no_vat'));

            CREATE UNIQUE INDEX uq_crm_req_primary_per_company
                ON crm.crm_company_requisites (crm_company_id)
                WHERE is_primary = true AND archived_at IS NULL;

            CREATE INDEX idx_crm_req_company_lookup
                ON crm.crm_company_requisites (company_id, crm_company_id)
                WHERE archived_at IS NULL;
        SQL);

        // 2.3 crm.crm_company_bank_accounts (+ parent company_id sync trigger)
        $schema->create('crm.crm_company_bank_accounts', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id')->nullable();
            $table->uuid('requisite_id');
            $table->string('bank_name', 255);
            $table->string('bik', 9)->nullable();
            $table->string('corr_account', 20)->nullable();
            $table->string('settlement_account', 34)->nullable();
            $table->string('iban', 34)->nullable();
            $table->string('swift_bic', 11)->nullable();
            $table->char('currency', 3)->default('RUB');
            $table->boolean('is_primary')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('archived_at')->nullable();

            $table->foreign('requisite_id', 'fk_crm_bank_req')
                ->references('id')->on('crm.crm_company_requisites')->cascadeOnDelete();
            $table->index(['company_id', 'requisite_id'], 'idx_crm_bank_req');
        });

        $db->unprepared(<<<'SQL'
            CREATE UNIQUE INDEX uq_crm_bank_primary_currency
                ON crm.crm_company_bank_accounts (requisite_id, currency)
                WHERE is_primary = true AND archived_at IS NULL;

            -- 3 Parent company_id-sync triggers (closes PG MATCH SIMPLE composite FK NULL bypass)
            CREATE OR REPLACE FUNCTION crm.trg_stages_match_pipeline_company()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_parent_company_id uuid;
            BEGIN
                SELECT company_id INTO v_parent_company_id
                  FROM crm.crm_pipelines
                 WHERE id = NEW.pipeline_id;

                IF NOT FOUND OR NEW.company_id IS DISTINCT FROM v_parent_company_id THEN
                    RAISE EXCEPTION 'crm_stages.company_id must match parent crm_pipelines.company_id'
                        USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER trg_crm_stages_company_sync
                BEFORE INSERT OR UPDATE OF company_id, pipeline_id ON crm.crm_stages
                FOR EACH ROW
                EXECUTE FUNCTION crm.trg_stages_match_pipeline_company();

            CREATE OR REPLACE FUNCTION crm.trg_req_match_company()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_parent_company_id uuid;
            BEGIN
                SELECT company_id INTO v_parent_company_id
                  FROM crm.crm_companies
                 WHERE id = NEW.crm_company_id;

                IF NOT FOUND OR NEW.company_id IS DISTINCT FROM v_parent_company_id THEN
                    RAISE EXCEPTION 'crm_company_requisites.company_id must match parent crm_companies.company_id'
                        USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER trg_crm_company_requisites_company_sync
                BEFORE INSERT OR UPDATE OF company_id, crm_company_id ON crm.crm_company_requisites
                FOR EACH ROW
                EXECUTE FUNCTION crm.trg_req_match_company();

            CREATE OR REPLACE FUNCTION crm.trg_bank_match_req()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_parent_company_id uuid;
            BEGIN
                SELECT company_id INTO v_parent_company_id
                  FROM crm.crm_company_requisites
                 WHERE id = NEW.requisite_id;

                IF NOT FOUND OR NEW.company_id IS DISTINCT FROM v_parent_company_id THEN
                    RAISE EXCEPTION 'crm_company_bank_accounts.company_id must match parent crm_company_requisites.company_id'
                        USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER trg_crm_company_bank_accounts_company_sync
                BEFORE INSERT OR UPDATE OF company_id, requisite_id ON crm.crm_company_bank_accounts
                FOR EACH ROW
                EXECUTE FUNCTION crm.trg_bank_match_req();
        SQL);

        // =====================================================================
        // 3. Cross-Company Shares & Deals (bigint minor money, locked FX, Shares RLS)
        // =====================================================================

        // 3.1 crm.crm_entity_shares
        $schema->create('crm.crm_entity_shares', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('owner_company_id');
            $table->uuid('shared_with_company_id');
            $table->string('entity_type', 16);
            $table->uuid('entity_id');
            $table->string('access_level', 16)->default('read');
            $table->uuid('granted_by');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(
                ['owner_company_id', 'shared_with_company_id', 'entity_type', 'entity_id'],
                'uq_crm_entity_shares_entry'
            );
            $table->index(['shared_with_company_id', 'entity_type', 'entity_id'], 'idx_crm_entity_shares_recipient');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_entity_shares
                ADD CONSTRAINT chk_crm_entity_shares_distinct_companies
                    CHECK (owner_company_id <> shared_with_company_id),
                ADD CONSTRAINT chk_crm_entity_shares_entity_type
                    CHECK (entity_type IN ('company', 'contact', 'deal')),
                ADD CONSTRAINT chk_crm_entity_shares_level
                    CHECK (access_level IN ('read', 'collaborate'));
        SQL);

        // 3.2 crm.crm_deals (ZERO float — strictly bigint minor units + numeric(18,8) FX rate)
        $schema->create('crm.crm_deals', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->uuid('pipeline_id');
            $table->uuid('stage_id');
            $table->uuid('pending_gate_stage_id')->nullable();
            $table->string('status', 16)->default('open');
            $table->string('title', 320);
            $table->uuid('crm_company_id')->nullable();
            $table->uuid('requisite_id')->nullable();
            $table->uuid('bank_account_id')->nullable();
            $table->uuid('source_id')->nullable();
            $table->uuid('source_request_id')->nullable();
            $table->uuid('source_lead_id')->nullable();
            $table->uuid('lost_reason_id')->nullable();
            $table->string('amount_mode', 16)->default('manual');
            $table->char('currency', 3)->default('RUB');
            $table->bigInteger('subtotal_minor')->default(0);
            $table->string('doc_discount_type', 16)->default('none');
            $table->smallInteger('doc_discount_bps')->default(0);
            $table->bigInteger('doc_discount_minor')->default(0);
            $table->bigInteger('discount_total_minor')->default(0);
            $table->bigInteger('tax_total_minor')->default(0);
            $table->bigInteger('amount_minor')->default(0);
            $table->char('base_currency', 3)->default('RUB');
            $table->decimal('fx_rate', 18, 8)->default(1);
            $table->string('fx_rate_source', 32)->default('identity');
            $table->timestampTz('fx_rate_as_of')->useCurrent();
            $table->bigInteger('amount_base_minor')->default(0);
            $table->boolean('fx_snapshot_locked')->default(false);
            $table->uuid('primary_quote_id')->nullable(); // Logical ref to commerce.b2b_*_quotes (V3)
            $table->uuid('commerz_order_id')->nullable(); // Logical ref to commerce.cmz_orders (V3)
            $table->smallInteger('win_probability')->default(0);
            $table->boolean('probability_is_manual')->default(false);
            $table->string('forecast_category', 16)->default('pipeline');
            $table->boolean('forecast_is_manual')->default(false);
            $table->date('expected_close_date')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->uuid('owner_id');
            $table->uuid('owner_department_id')->nullable();
            $table->timestampTz('stage_entered_at')->useCurrent();
            $table->timestampTz('rotten_snoozed_until')->nullable();
            $table->string('paused_reason', 64)->nullable();
            $table->jsonb('custom_fields')->default(DB::raw("'{}'::jsonb"));
            $table->integer('version')->default(1);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('archived_at')->nullable();

            $table->foreign('pipeline_id', 'fk_crm_deals_pipeline')
                ->references('id')->on('crm.crm_pipelines')->restrictOnDelete();
            $table->foreign('stage_id', 'fk_crm_deals_stage')
                ->references('id')->on('crm.crm_stages')->restrictOnDelete();
            $table->foreign('pending_gate_stage_id', 'fk_crm_deals_pending_stage')
                ->references('id')->on('crm.crm_stages')->nullOnDelete();
            $table->foreign('crm_company_id', 'fk_crm_deals_company')
                ->references('id')->on('crm.crm_companies')->nullOnDelete();
            $table->foreign('requisite_id', 'fk_crm_deals_requisite')
                ->references('id')->on('crm.crm_company_requisites')->nullOnDelete();
            $table->foreign('bank_account_id', 'fk_crm_deals_bank')
                ->references('id')->on('crm.crm_company_bank_accounts')->nullOnDelete();
            $table->foreign('source_id', 'fk_crm_deals_source')
                ->references('id')->on('crm.crm_sources')->nullOnDelete();
            $table->foreign('lost_reason_id', 'fk_crm_deals_lost_reason')
                ->references('id')->on('crm.crm_lost_reasons')->restrictOnDelete();

            $table->index(['company_id', 'pipeline_id', 'stage_id', 'updated_at'], 'idx_crm_deals_kanban');
            $table->index(['company_id', 'owner_id', 'status', 'expected_close_date'], 'idx_crm_deals_forecast');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_deals
                ADD CONSTRAINT chk_crm_deals_status
                    CHECK (status IN ('open', 'won', 'lost')),
                ADD CONSTRAINT chk_crm_deals_amount_mode
                    CHECK (amount_mode IN ('manual', 'items', 'synced_quote')),
                ADD CONSTRAINT chk_crm_deals_synced_quote
                    CHECK (amount_mode <> 'synced_quote' OR primary_quote_id IS NOT NULL),
                ADD CONSTRAINT chk_crm_deals_lost_reason
                    CHECK (status <> 'lost' OR lost_reason_id IS NOT NULL),
                ADD CONSTRAINT chk_crm_deals_discount_exclusive
                    CHECK (
                        (doc_discount_type = 'none'    AND doc_discount_bps = 0 AND doc_discount_minor = 0)
                        OR (doc_discount_type = 'percent' AND doc_discount_bps BETWEEN 0 AND 10000)
                        OR (doc_discount_type = 'fixed'   AND doc_discount_bps = 0 AND doc_discount_minor >= 0)
                    ),
                ADD CONSTRAINT chk_crm_deals_money_nonneg
                    CHECK (
                        subtotal_minor >= 0 AND discount_total_minor >= 0
                        AND tax_total_minor >= 0 AND amount_minor >= 0
                        AND amount_base_minor >= 0 AND fx_rate > 0
                    ),
                ADD CONSTRAINT chk_crm_deals_win_prob
                    CHECK (win_probability BETWEEN 0 AND 100);
        SQL);

        // 3.3 crm.crm_stage_history (Multi-entity: request | lead | deal)
        $schema->create('crm.crm_stage_history', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->string('entity_type', 16);
            $table->uuid('entity_id');
            $table->uuid('from_pipeline_id')->nullable();
            $table->uuid('to_pipeline_id');
            $table->uuid('from_stage_id')->nullable();
            $table->uuid('to_stage_id');
            $table->string('transition_kind', 24);
            $table->integer('visit_seq')->default(1);
            $table->boolean('is_terminal_entry')->default(false);
            $table->timestampTz('entered_at')->useCurrent();
            $table->timestampTz('exited_at')->nullable();
            $table->bigInteger('dwell_time_seconds')->nullable();
            $table->bigInteger('amount_minor_snap')->nullable();
            $table->char('currency_snap', 3)->nullable();
            $table->smallInteger('win_prob_snap')->nullable();
            $table->uuid('changed_by');
            $table->text('reason_text')->nullable();

            $table->index(['company_id', 'entity_type', 'entity_id', 'entered_at'], 'idx_crm_stage_history_entity');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_stage_history
                ADD CONSTRAINT chk_crm_stage_history_entity_type
                    CHECK (entity_type IN ('request', 'lead', 'deal')),
                ADD CONSTRAINT chk_crm_stage_history_transition_kind
                    CHECK (transition_kind IN (
                        'initial', 'stage_move', 'pipeline_transfer',
                        'close_won', 'close_lost', 'reopen', 'convert'
                    )),
                ADD CONSTRAINT chk_crm_stage_history_visit_seq
                    CHECK (visit_seq >= 1),
                ADD CONSTRAINT chk_crm_stage_history_exited_monotonic
                    CHECK (exited_at IS NULL OR exited_at >= entered_at),
                ADD CONSTRAINT chk_crm_stage_history_dwell_nonneg
                    CHECK (dwell_time_seconds IS NULL OR dwell_time_seconds >= 0);

            CREATE UNIQUE INDEX uq_crm_stage_history_open_segment
                ON crm.crm_stage_history (company_id, entity_type, entity_id)
                WHERE exited_at IS NULL;
        SQL);

        // =====================================================================
        // 4. Universal Relations (`COLLATE "C"`) & Activities (Bookmark Q29)
        // =====================================================================

        // 4.1 crm.crm_relation_defs & crm.crm_relations (explicit COLLATE "C" for upgrade-safe B-trees)
        $db->unprepared(<<<'SQL'
            CREATE TABLE crm.crm_relation_defs (
                id            uuid        PRIMARY KEY DEFAULT uuidv7(),
                company_id    uuid        NULL,
                code          varchar(64) COLLATE "C" NOT NULL,
                source_type   varchar(32) COLLATE "C" NOT NULL,
                target_type   varchar(32) COLLATE "C" NOT NULL,
                label         varchar(160) NOT NULL,
                inverse_label varchar(160) NULL,
                is_directed   boolean     NOT NULL DEFAULT true,
                is_system     boolean     NOT NULL DEFAULT false,
                created_at    timestamptz NOT NULL DEFAULT now(),
                archived_at   timestamptz NULL
            );

            CREATE UNIQUE INDEX uq_crm_relation_defs_code_active
                ON crm.crm_relation_defs (company_id, code) NULLS NOT DISTINCT
                WHERE archived_at IS NULL;

            CREATE TABLE crm.crm_relations (
                id            uuid        PRIMARY KEY DEFAULT uuidv7(),
                company_id    uuid        NOT NULL,
                source_type   varchar(32) COLLATE "C" NOT NULL,
                source_id     uuid        NOT NULL,
                relation_type varchar(64) COLLATE "C" NOT NULL,
                target_type   varchar(32) COLLATE "C" NOT NULL,
                target_id     uuid        NOT NULL,
                metadata      jsonb       NOT NULL DEFAULT '{}'::jsonb,
                created_by    uuid        NOT NULL,
                created_at    timestamptz NOT NULL DEFAULT now(),
                archived_at   timestamptz NULL,
                CONSTRAINT chk_relations_no_self
                    CHECK (NOT (source_type = target_type AND source_id = target_id))
            );

            CREATE UNIQUE INDEX uq_crm_relations_active_edge
                ON crm.crm_relations (company_id, source_type, source_id, relation_type, target_type, target_id)
                WHERE archived_at IS NULL;

            CREATE INDEX idx_crm_relations_reverse_target
                ON crm.crm_relations (company_id, target_type, target_id)
                WHERE archived_at IS NULL;
        SQL);

        // 4.2 crm.crm_activities (Bookmark Q29 email dedupe partial unique index)
        $schema->create('crm.crm_activities', static function (Blueprint $table): void {
            $table->uuid('id')->default(DB::raw('uuidv7()'))->primary();
            $table->uuid('company_id');
            $table->string('activity_type', 16);
            $table->string('status', 16)->default('planned');
            $table->string('direction', 8)->nullable();
            $table->string('subject', 320);
            $table->text('description')->nullable();
            $table->uuid('owner_id');
            $table->uuid('owner_department_id')->nullable();
            $table->timestampTz('scheduled_at')->nullable();
            $table->timestampTz('due_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->integer('duration_sec')->nullable();
            $table->boolean('is_private')->default(false);
            $table->uuid('calendar_event_id')->nullable(); // Logical MeetingPairService ref to office_ops.cal_events (V3)
            $table->jsonb('email_meta')->nullable();
            $table->jsonb('call_meta')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('archived_at')->nullable();

            $table->index(['company_id', 'calendar_event_id'], 'idx_crm_activities_calendar_event');
        });

        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_activities
                ADD CONSTRAINT chk_crm_activities_type
                    CHECK (activity_type IN ('call', 'email', 'meeting')),
                ADD CONSTRAINT chk_crm_activities_status
                    CHECK (status IN ('planned', 'done', 'canceled', 'missed')),
                ADD CONSTRAINT chk_crm_activities_direction
                    CHECK (direction IS NULL OR direction IN ('in', 'out')),
                ADD CONSTRAINT chk_crm_activities_duration
                    CHECK (duration_sec IS NULL OR duration_sec >= 0);

            -- Q29: Deduplicates inbound/outbound email ingestion across retries and CC fan-out
            CREATE UNIQUE INDEX uq_crm_activities_q29_email_message_id
                ON crm.crm_activities (company_id, (email_meta->>'message_id'))
                WHERE activity_type = 'email'
                  AND email_meta->>'message_id' IS NOT NULL
                  AND archived_at IS NULL;
        SQL);

        // =====================================================================
        // 5. Monthly Co-Partitioned `crm_timeline` & `crm_timeline_targets`
        //    STRICTLY WITHOUT `DEFAULT` PARTITION (V8 / DETACH CONCURRENTLY)
        // =====================================================================
        $db->unprepared(<<<'SQL'
            CREATE TABLE crm.crm_timeline (
                id               uuid        NOT NULL DEFAULT uuidv7(),
                occurred_at      timestamptz NOT NULL,
                company_id       uuid        NOT NULL,
                entry_type       varchar(48) NOT NULL,
                visibility_scope varchar(24) NOT NULL DEFAULT 'public_to_record',
                author_id        uuid        NULL,
                source_module    varchar(32) NOT NULL,
                source_event_id  uuid        NULL,
                source_ref_type  varchar(32) NULL,
                source_ref_id    uuid        NULL,
                title            varchar(320) NULL,
                body             text        NULL,
                payload          jsonb       NOT NULL DEFAULT '{}'::jsonb,
                is_editable      boolean     NOT NULL DEFAULT false,
                edited_at        timestamptz NULL,
                hidden_at        timestamptz NULL,
                hidden_by        uuid        NULL,
                hide_reason      text        NULL,
                created_at       timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (id, occurred_at),
                CONSTRAINT chk_crm_timeline_visibility
                    CHECK (visibility_scope IN ('public_to_record', 'internal_team', 'finance_restricted', 'private_author'))
            ) PARTITION BY RANGE (occurred_at);

            CREATE UNIQUE INDEX uq_crm_timeline_source_event
                ON crm.crm_timeline (company_id, source_event_id, occurred_at)
                WHERE source_event_id IS NOT NULL;

            CREATE TABLE crm.crm_timeline_targets (
                company_id        uuid        NOT NULL,
                entity_type       varchar(24) NOT NULL,
                entity_id         uuid        NOT NULL,
                occurred_at       timestamptz NOT NULL,
                timeline_id       uuid        NOT NULL,
                visibility_scope  varchar(24) NOT NULL DEFAULT 'public_to_record',
                author_id         uuid        NULL,
                is_hidden         boolean     NOT NULL DEFAULT false,
                is_primary_target boolean     NOT NULL DEFAULT false,
                PRIMARY KEY (company_id, entity_type, entity_id, occurred_at, timeline_id),
                CONSTRAINT chk_crm_timeline_targets_visibility
                    CHECK (visibility_scope IN ('public_to_record', 'internal_team', 'finance_restricted', 'private_author'))
            ) PARTITION BY RANGE (occurred_at);

            -- Pre-LIMIT LATERAL Top-K covering index (no short-page defects)
            CREATE INDEX idx_crm_timeline_targets_topk
                ON crm.crm_timeline_targets (company_id, entity_type, entity_id, occurred_at DESC, timeline_id DESC)
                INCLUDE (visibility_scope, author_id)
                WHERE is_hidden = false;

            -- Partition factory maintaining >= 3 future monthly child partitions with ENABLE+FORCE RLS
            CREATE OR REPLACE FUNCTION crm.ensure_timeline_partition(p_month date)
            RETURNS void
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_start   timestamptz := date_trunc('month', p_month)::timestamptz;
                v_end     timestamptz := (date_trunc('month', p_month) + interval '1 month')::timestamptz;
                v_suffix  text        := to_char(v_start, '"y"YYYY"m"MM');
                v_tl_part text        := 'crm_timeline_' || v_suffix;
                v_tg_part text        := 'crm_timeline_targets_' || v_suffix;
            BEGIN
                EXECUTE format(
                    'CREATE TABLE IF NOT EXISTS crm.%I PARTITION OF crm.crm_timeline FOR VALUES FROM (%L) TO (%L)',
                    v_tl_part, v_start, v_end
                );
                EXECUTE format(
                    'CREATE TABLE IF NOT EXISTS crm.%I PARTITION OF crm.crm_timeline_targets FOR VALUES FROM (%L) TO (%L)',
                    v_tg_part, v_start, v_end
                );

                FOREACH v_suffix IN ARRAY ARRAY[v_tl_part, v_tg_part] LOOP
                    EXECUTE format('ALTER TABLE crm.%I ENABLE ROW LEVEL SECURITY', v_suffix);
                    EXECUTE format('ALTER TABLE crm.%I FORCE  ROW LEVEL SECURITY', v_suffix);
                    EXECUTE format('REVOKE ALL ON TABLE crm.%I FROM PUBLIC', v_suffix);
                    EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE crm.%I TO crm_core_runtime, crm_core_worker', v_suffix);
                    EXECUTE format('REVOKE TRUNCATE ON TABLE crm.%I FROM crm_core_runtime, crm_core_worker', v_suffix);
                    -- L2-37: Ensure every newly attached child partition is readable by archiver & logical replicator
                    EXECUTE format('GRANT SELECT ON TABLE crm.%I TO flexcrm_archiver, flexcrm_replicator', v_suffix);
                END LOOP;
            END;
            $$;

            -- Pre-allocate current + 3 future monthly partitions (0 DEFAULT partition)
            SELECT crm.ensure_timeline_partition((date_trunc('month', current_date) + (n || ' month')::interval)::date)
              FROM generate_series(0, 3) AS n;
        SQL);

        // =====================================================================
        // 6. ENABLE + FORCE RLS Policies Across Schema `crm`
        //    (L2-01 Outer ::uuid[] Cast; L2-06 4-Policy Command-Specific Template A)
        // =====================================================================
        $db->unprepared(<<<'SQL'
            -- 6.1 Split Template B on nullable-company_id master/template tables
            --     (Documented shared-row OR exception for holding-wide templates when company_id IS NULL)
            DO $$
            DECLARE
                v_tbl text;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY[
                    'crm_sources',
                    'crm_lost_reasons',
                    'crm_pipelines',
                    'crm_stages',
                    'crm_companies',
                    'crm_company_requisites',
                    'crm_company_bank_accounts',
                    'crm_relation_defs'
                ] LOOP
                    EXECUTE format('ALTER TABLE crm.%I ENABLE ROW LEVEL SECURITY', v_tbl);
                    EXECUTE format('ALTER TABLE crm.%I FORCE  ROW LEVEL SECURITY', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON crm.%I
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
                        CREATE POLICY %I ON crm.%I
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
                        CREATE POLICY %I ON crm.%I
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
                        CREATE POLICY %I ON crm.%I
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
                        CREATE POLICY %I ON crm.%I
                            AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_tbl);
                END LOOP;
            END;
            $$;

            -- 6.2 crm_entity_shares custom RLS (documented OR on SELECT: owner OR shared_with;
            --     command-specific INSERT/UPDATE/DELETE strictly to owner_company_id)
            ALTER TABLE crm.crm_entity_shares ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_entity_shares FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_crm_entity_shares_select ON crm.crm_entity_shares
                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    owner_company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    OR shared_with_company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_crm_entity_shares_insert ON crm.crm_entity_shares
                AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    owner_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND owner_company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_crm_entity_shares_update ON crm.crm_entity_shares
                AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    owner_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND owner_company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                )
                WITH CHECK (
                    owner_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND owner_company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_crm_entity_shares_delete ON crm.crm_entity_shares
                AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    owner_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND owner_company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_crm_entity_shares_system ON crm.crm_entity_shares
                AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- 6.3 crm_deals: Command-specific Template A + documented crm_entity_shares SELECT predicate (ADR-037)
            ALTER TABLE crm.crm_deals ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_deals FORCE  ROW LEVEL SECURITY;

            CREATE POLICY p_crm_deals_select ON crm.crm_deals
                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                    OR EXISTS (
                        SELECT 1
                        FROM crm.crm_entity_shares s
                        WHERE s.entity_type = 'deal'
                          AND s.entity_id = crm_deals.id
                          AND s.owner_company_id = crm_deals.company_id
                          AND s.shared_with_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                          AND (s.expires_at IS NULL OR s.expires_at > clock_timestamp())
                    )
                );

            CREATE POLICY p_crm_deals_insert ON crm.crm_deals
                AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_crm_deals_update ON crm.crm_deals
                AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                )
                WITH CHECK (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_crm_deals_delete ON crm.crm_deals
                AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                );

            CREATE POLICY p_crm_deals_system ON crm.crm_deals
                AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- 6.4 Command-Specific 4-Policy Template A (L2-01 & L2-06) on company-owned CRM tables
            DO $$
            DECLARE
                v_tbl text;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY[
                    'crm_stage_history',
                    'crm_relations',
                    'crm_activities',
                    'crm_timeline',
                    'crm_timeline_targets'
                ] LOOP
                    EXECUTE format('ALTER TABLE crm.%I ENABLE ROW LEVEL SECURITY', v_tbl);
                    EXECUTE format('ALTER TABLE crm.%I FORCE  ROW LEVEL SECURITY', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON crm.%I
                            AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                            USING (
                                company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_select', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON crm.%I
                            AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                            WITH CHECK (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_insert', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON crm.%I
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
                        CREATE POLICY %I ON crm.%I
                            AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                            USING (
                                company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                            )
                    $p$, 'p_' || v_tbl || '_delete', v_tbl);

                    EXECUTE format($p$
                        CREATE POLICY %I ON crm.%I
                            AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                            USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                            WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    $p$, 'p_' || v_tbl || '_system', v_tbl);
                END LOOP;
            END;
            $$;

            -- Least-privilege grants (ZERO grants to comms_social_runtime — Safety #8; ZERO TRUNCATE; L2-37 archiver/replicator)
            REVOKE ALL ON ALL TABLES IN SCHEMA crm FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA crm TO crm_core_runtime, crm_core_worker;
            REVOKE TRUNCATE ON ALL TABLES IN SCHEMA crm FROM crm_core_runtime, crm_core_worker;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA crm TO crm_core_runtime, crm_core_worker;

            -- L2-37: Archiver & logical replicator read grants + future partitions (owner AND migrator)
            GRANT SELECT ON ALL TABLES IN SCHEMA crm TO flexcrm_archiver, flexcrm_replicator;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA crm TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA crm
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA crm
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA crm
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA crm
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
        SQL);
    }

    public function down(): void
    {
        $conn = $this->getConnection() ?? (string) config('database.default');
        $this->assertDisposableDownAllowed($conn);

        $db = DB::connection($conn);
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS crm.ensure_timeline_partition(date);
            DROP TABLE IF EXISTS crm.crm_timeline_targets CASCADE;
            DROP TABLE IF EXISTS crm.crm_timeline CASCADE;
            DROP TABLE IF EXISTS crm.crm_activities;
            DROP TABLE IF EXISTS crm.crm_relations;
            DROP TABLE IF EXISTS crm.crm_relation_defs;
            DROP TABLE IF EXISTS crm.crm_stage_history;
            DROP TABLE IF EXISTS crm.crm_deals;
            DROP TABLE IF EXISTS crm.crm_entity_shares;
            DROP TABLE IF EXISTS crm.crm_company_bank_accounts;
            DROP TABLE IF EXISTS crm.crm_company_requisites;
            DROP TABLE IF EXISTS crm.crm_companies;
            DROP TABLE IF EXISTS crm.crm_stages;
            DROP TABLE IF EXISTS crm.crm_pipelines;
            DROP TABLE IF EXISTS crm.crm_lost_reasons;
            DROP TABLE IF EXISTS crm.crm_sources;

            DROP FUNCTION IF EXISTS crm.trg_bank_match_req();
            DROP FUNCTION IF EXISTS crm.trg_req_match_company();
            DROP FUNCTION IF EXISTS crm.trg_stages_match_pipeline_company();
            DROP FUNCTION IF EXISTS crm.advisory_key(text, text);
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
