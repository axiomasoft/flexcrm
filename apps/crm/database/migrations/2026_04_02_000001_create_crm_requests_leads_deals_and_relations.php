<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'crm';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    private const array TABLES = [
        'crm_requests', 'crm_leads', 'crm_deals', 'crm_deal_contacts', 'crm_deal_quotes',
        'crm_deal_items', 'crm_stage_history', 'crm_relation_defs', 'crm_relations',
    ];


    private function connection(): Connection
    {
        $db = DB::connection($this->getConnection());
        if ($db->transactionLevel() !== 1 || !$db->scalar(
            "SELECT pg_catalog.current_setting('server_version_num')::int / 10000 = 19", [], false,
        )) {
            throw new RuntimeException('CRM sales migration requires a PostgreSQL 19 transaction.');
        }
        $db->unprepared("SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '60s'; SET LOCAL ROLE crm_core_owner; SET LOCAL search_path = pg_catalog, crm, pg_temp");

        return $db;
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = $this->connection();
        $this->createSalesTables($db);
        $this->createChildTables($db);
        $this->createHistoryAndRelations($db);
        foreach (self::TABLES as $table) {
            $this->applyPolicies($db, $table);
        }
        $this->protectSalesState($db);
        $db->unprepared('RESET ROLE');
    }

    private function createSalesTables(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE crm.crm_requests (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                pipeline_id uuid NOT NULL REFERENCES crm.crm_pipelines(id),
                stage_id uuid NOT NULL REFERENCES crm.crm_stages(id),
                status varchar(16) NOT NULL DEFAULT 'new' CHECK (status IN ('new','triage','qualified','converted','rejected','spam')),
                priority smallint NOT NULL DEFAULT 0,
                source_id uuid REFERENCES crm.crm_sources(id),
                conversation_id uuid,
                intake_channel varchar(32) NOT NULL,
                external_ref varchar(255),
                subject varchar(255) NOT NULL,
                description text,
                requester_name varchar(380),
                requester_phone_raw varchar(128),
                requester_phone_e164 varchar(16),
                requester_email_raw varchar(320),
                requester_email_lower varchar(320),
                requester_company_name varchar(255),
                requester_inn varchar(12),
                estimated_amount_minor bigint CHECK (estimated_amount_minor >= 0),
                currency char(3) NOT NULL DEFAULT 'RUB',
                utm_jsonb jsonb NOT NULL DEFAULT '{}',
                dedupe_hints_jsonb jsonb NOT NULL DEFAULT '{}',
                enrichment_payload jsonb NOT NULL DEFAULT '{}',
                custom_fields jsonb NOT NULL DEFAULT '{}',
                owner_id uuid, owner_department_id uuid,
                sla_first_response_due_at timestamptz,
                first_responded_at timestamptz,
                sla_breached_at timestamptz,
                reject_reason_id uuid REFERENCES crm.crm_lost_reasons(id),
                converted_at timestamptz, converted_by uuid,
                converted_company_id uuid REFERENCES crm.crm_companies(id),
                converted_contact_id uuid REFERENCES crm.crm_contacts(id),
                converted_lead_id uuid,
                converted_deal_id uuid,
                version int NOT NULL DEFAULT 1 CHECK (version > 0),
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(), updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (company_id, id),
                CONSTRAINT chk_request_converted_fields CHECK (status <> 'converted' OR
                    (converted_at IS NOT NULL AND (converted_lead_id IS NOT NULL OR converted_deal_id IS NOT NULL)))
            );
            CREATE UNIQUE INDEX crm_requests_external_ref_uq ON crm.crm_requests (company_id, intake_channel, external_ref)
                WHERE external_ref IS NOT NULL AND archived_at IS NULL;
            CREATE INDEX crm_requests_kanban_idx ON crm.crm_requests (company_id, pipeline_id, stage_id, updated_at DESC) WHERE archived_at IS NULL;
            CREATE TABLE crm.crm_leads (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                pipeline_id uuid NOT NULL REFERENCES crm.crm_pipelines(id),
                stage_id uuid NOT NULL REFERENCES crm.crm_stages(id),
                source_id uuid REFERENCES crm.crm_sources(id),
                source_request_id uuid,
                contact_id uuid REFERENCES crm.crm_contacts(id),
                crm_company_id uuid REFERENCES crm.crm_companies(id),
                junk_reason_id uuid REFERENCES crm.crm_lost_reasons(id),
                status varchar(16) NOT NULL DEFAULT 'open' CHECK (status IN ('open','converted','junk')),
                title varchar(255) NOT NULL,
                estimated_amount_minor bigint CHECK (estimated_amount_minor >= 0),
                currency char(3) NOT NULL DEFAULT 'RUB',
                owner_id uuid NOT NULL, owner_department_id uuid,
                converted_at timestamptz, converted_by uuid,
                converted_deal_id uuid,
                custom_fields jsonb NOT NULL DEFAULT '{}',
                version int NOT NULL DEFAULT 1 CHECK (version > 0),
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(), updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (company_id, id),
                FOREIGN KEY (company_id, source_request_id) REFERENCES crm.crm_requests(company_id, id),
                CHECK (status <> 'converted' OR (converted_at IS NOT NULL AND converted_deal_id IS NOT NULL))
            );
            CREATE INDEX crm_leads_kanban_idx ON crm.crm_leads (company_id, pipeline_id, stage_id, updated_at DESC) WHERE archived_at IS NULL;
            CREATE TABLE crm.crm_deals (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                pipeline_id uuid NOT NULL REFERENCES crm.crm_pipelines(id),
                stage_id uuid NOT NULL REFERENCES crm.crm_stages(id),
                pending_gate_stage_id uuid REFERENCES crm.crm_stages(id),
                status varchar(16) NOT NULL DEFAULT 'open' CHECK (status IN ('open','won','lost')),
                title varchar(255) NOT NULL,
                crm_company_id uuid REFERENCES crm.crm_companies(id),
                requisite_id uuid REFERENCES crm.crm_company_requisites(id),
                bank_account_id uuid REFERENCES crm.crm_company_bank_accounts(id),
                source_id uuid REFERENCES crm.crm_sources(id),
                source_request_id uuid,
                source_lead_id uuid,
                lost_reason_id uuid REFERENCES crm.crm_lost_reasons(id),
                amount_mode varchar(16) NOT NULL DEFAULT 'manual' CHECK (amount_mode IN ('manual','items','synced_quote')),
                currency char(3) NOT NULL DEFAULT 'RUB',
                subtotal_minor bigint NOT NULL DEFAULT 0 CHECK (subtotal_minor >= 0),
                doc_discount_type varchar(8) NOT NULL DEFAULT 'none',
                doc_discount_bps int NOT NULL DEFAULT 0 CHECK (doc_discount_bps BETWEEN 0 AND 10000),
                doc_discount_minor bigint NOT NULL DEFAULT 0 CHECK (doc_discount_minor >= 0),
                discount_total_minor bigint NOT NULL DEFAULT 0 CHECK (discount_total_minor >= 0),
                tax_total_minor bigint NOT NULL DEFAULT 0 CHECK (tax_total_minor >= 0), amount_minor bigint NOT NULL DEFAULT 0 CHECK (amount_minor >= 0),
                base_currency char(3) NOT NULL DEFAULT 'RUB',
                fx_rate numeric(18,8) NOT NULL DEFAULT 1 CHECK (fx_rate > 0 AND fx_rate <> 'NaN'),
                fx_rate_source varchar(64), fx_rate_as_of timestamptz,
                amount_base_minor bigint NOT NULL DEFAULT 0 CHECK (amount_base_minor >= 0),
                fx_snapshot_locked boolean NOT NULL DEFAULT false, primary_quote_id uuid, commerz_order_id uuid,
                win_probability smallint NOT NULL DEFAULT 0 CHECK (win_probability BETWEEN 0 AND 100),
                probability_is_manual boolean NOT NULL DEFAULT false, forecast_category varchar(16) NOT NULL DEFAULT 'pipeline' CHECK (forecast_category IN ('pipeline','best_case','commit','closed_won','omitted')),
                forecast_is_manual boolean NOT NULL DEFAULT false,
                expected_close_date date,
                closed_at timestamptz,
                owner_id uuid NOT NULL, owner_department_id uuid,
                stage_entered_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                rotten_snoozed_until timestamptz,
                rotten_paused_reason text,
                custom_fields jsonb NOT NULL DEFAULT '{}',
                version int NOT NULL DEFAULT 1 CHECK (version > 0),
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(), updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (company_id, id),
                FOREIGN KEY (company_id, source_request_id) REFERENCES crm.crm_requests(company_id, id),
                FOREIGN KEY (company_id, source_lead_id) REFERENCES crm.crm_leads(company_id, id),
                CHECK ((doc_discount_type = 'none' AND doc_discount_bps = 0 AND doc_discount_minor = 0) OR
                    (doc_discount_type = 'percent' AND doc_discount_bps > 0) OR
                    (doc_discount_type = 'fixed' AND doc_discount_bps = 0)),
                CHECK (status <> 'lost' OR lost_reason_id IS NOT NULL),
                CHECK (amount_mode <> 'synced_quote' OR primary_quote_id IS NOT NULL),
                CHECK ((status = 'open' AND commerz_order_id IS NULL) OR fx_snapshot_locked)
            );
            ALTER TABLE crm.crm_requests
                ADD FOREIGN KEY (company_id, converted_lead_id) REFERENCES crm.crm_leads(company_id, id),
                ADD FOREIGN KEY (company_id, converted_deal_id) REFERENCES crm.crm_deals(company_id, id);
            ALTER TABLE crm.crm_leads ADD FOREIGN KEY (company_id, converted_deal_id) REFERENCES crm.crm_deals(company_id, id);
            CREATE INDEX crm_deals_kanban_idx ON crm.crm_deals (company_id, pipeline_id, stage_id, updated_at DESC) WHERE archived_at IS NULL;
            CREATE INDEX crm_deals_forecast_idx ON crm.crm_deals (company_id, pipeline_id, expected_close_date, forecast_category) WHERE archived_at IS NULL AND status = 'open';
            SQL);
    }

    private function createChildTables(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE crm.crm_deal_contacts (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                deal_id uuid NOT NULL,
                crm_contact_id uuid NOT NULL,
                deal_role varchar(64),
                influence_level smallint CHECK (influence_level BETWEEN 1 AND 5),
                is_primary boolean NOT NULL DEFAULT false,
                UNIQUE (company_id, deal_id, crm_contact_id),
                FOREIGN KEY (company_id, deal_id) REFERENCES crm.crm_deals(company_id, id) ON DELETE CASCADE,
                FOREIGN KEY (company_id, crm_contact_id) REFERENCES crm.crm_contacts(company_id, id) ON DELETE CASCADE
            );
            CREATE UNIQUE INDEX crm_deal_contacts_primary_uq ON crm.crm_deal_contacts (company_id, deal_id) WHERE is_primary;
            CREATE TABLE crm.crm_deal_quotes (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                deal_id uuid NOT NULL,
                quote_kind text NOT NULL CHECK (quote_kind IN ('quote_request','staged_quote','negotiated_quote')),
                commerz_quote_id uuid NOT NULL,
                quote_status text NOT NULL,
                quote_number varchar(64),
                quote_version int NOT NULL CHECK (quote_version > 0),
                currency char(3) NOT NULL,
                total_minor bigint NOT NULL CHECK (total_minor >= 0),
                valid_until timestamptz,
                is_synced boolean NOT NULL DEFAULT false,
                last_synced_at timestamptz,
                UNIQUE (company_id, deal_id, quote_kind, commerz_quote_id),
                FOREIGN KEY (company_id, deal_id) REFERENCES crm.crm_deals(company_id, id) ON DELETE CASCADE
            );
            CREATE UNIQUE INDEX crm_deal_quotes_synced_uq ON crm.crm_deal_quotes (company_id, deal_id) WHERE is_synced;
            CREATE TABLE crm.crm_deal_items (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                deal_id uuid NOT NULL,
                source varchar(16) NOT NULL CHECK (source IN ('manual','commerz_quote')),
                product_ref varchar(128),
                quote_line_key varchar(64),
                sku varchar(128),
                name varchar(255) NOT NULL,
                unit_code varchar(32),
                quantity numeric(18,4) NOT NULL CHECK (quantity > 0 AND quantity <> 'NaN'),
                unit_price_minor bigint NOT NULL CHECK (unit_price_minor >= 0),
                currency char(3) NOT NULL,
                discount_type varchar(8) NOT NULL CHECK (discount_type IN ('none','percent','fixed')),
                discount_bps int NOT NULL CHECK (discount_bps BETWEEN 0 AND 10000),
                discount_minor bigint NOT NULL CHECK (discount_minor >= 0),
                allocated_doc_disc_minor bigint NOT NULL CHECK (allocated_doc_disc_minor >= 0),
                tax_mode varchar(8) NOT NULL CHECK (tax_mode IN ('included','excluded','none')),
                tax_rate_code varchar(8) NOT NULL CHECK (tax_rate_code IN ('vat_22','vat_10','vat_7','vat_5','vat_0','no_vat')),
                line_net_minor bigint NOT NULL CHECK (line_net_minor >= 0),
                line_tax_minor bigint NOT NULL CHECK (line_tax_minor >= 0),
                line_total_minor bigint NOT NULL CHECK (line_total_minor >= 0),
                sort_order int NOT NULL,
                CHECK (line_net_minor + line_tax_minor = line_total_minor),
                CHECK ((discount_type = 'none' AND discount_bps = 0 AND discount_minor = 0) OR
                    (discount_type = 'percent' AND discount_bps > 0) OR (discount_type = 'fixed' AND discount_bps = 0)),
                CHECK ((source = 'commerz_quote') = (quote_line_key IS NOT NULL)),
                FOREIGN KEY (company_id, deal_id) REFERENCES crm.crm_deals(company_id, id) ON DELETE CASCADE
            );
            CREATE INDEX crm_deal_items_sort_idx ON crm.crm_deal_items (company_id, deal_id, sort_order);
            CREATE UNIQUE INDEX crm_deal_items_quote_key_uq ON crm.crm_deal_items (company_id, deal_id, quote_line_key) WHERE quote_line_key IS NOT NULL;
            SQL);
    }

    private function createHistoryAndRelations(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE crm.crm_stage_history (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                entity_type varchar(16) NOT NULL CHECK (entity_type IN ('request','lead','deal')),
                entity_id uuid NOT NULL,
                from_pipeline_id uuid REFERENCES crm.crm_pipelines(id),
                to_pipeline_id uuid NOT NULL REFERENCES crm.crm_pipelines(id),
                from_stage_id uuid REFERENCES crm.crm_stages(id),
                to_stage_id uuid NOT NULL REFERENCES crm.crm_stages(id),
                transition_kind varchar(24) NOT NULL CHECK (transition_kind IN ('initial','stage_move','pipeline_transfer','close_won','close_lost','reopen','convert')),
                visit_seq int NOT NULL CHECK (visit_seq >= 1),
                is_terminal_entry boolean NOT NULL,
                entered_at timestamptz NOT NULL,
                exited_at timestamptz CHECK (exited_at >= entered_at),
                dwell_time_seconds bigint CHECK (dwell_time_seconds >= 0),
                amount_minor_snap bigint,
                currency_snap char(3),
                win_prob_snap smallint CHECK (win_prob_snap BETWEEN 0 AND 100),
                changed_by uuid NOT NULL,
                reason_text text,
                UNIQUE (company_id, entity_type, entity_id, visit_seq)
            );
            CREATE UNIQUE INDEX crm_stage_history_open_uq ON crm.crm_stage_history (company_id, entity_type, entity_id) WHERE exited_at IS NULL;
            CREATE INDEX crm_stage_history_recent_idx ON crm.crm_stage_history (company_id, entity_type, entity_id, entered_at DESC);
            CREATE TABLE crm.crm_relation_defs (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid,
                code varchar(64) COLLATE "C" NOT NULL,
                source_type varchar(32) COLLATE "C" NOT NULL,
                target_type varchar(32) COLLATE "C" NOT NULL,
                label varchar(160) NOT NULL,
                inverse_label varchar(160),
                is_directed boolean NOT NULL DEFAULT true,
                is_system boolean NOT NULL DEFAULT false,
                max_targets int CHECK (max_targets > 0),
                max_sources int CHECK (max_sources > 0),
                archived_at timestamptz
            );
            CREATE UNIQUE INDEX crm_relation_defs_code_uq ON crm.crm_relation_defs (company_id, code) NULLS NOT DISTINCT WHERE archived_at IS NULL;
            CREATE TABLE crm.crm_relations (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                source_type varchar(32) COLLATE "C" NOT NULL,
                source_id uuid NOT NULL,
                relation_type varchar(64) COLLATE "C" NOT NULL,
                target_type varchar(32) COLLATE "C" NOT NULL,
                target_id uuid NOT NULL,
                metadata jsonb NOT NULL DEFAULT '{}',
                created_by uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                archived_at timestamptz,
                CONSTRAINT chk_relations_no_self CHECK (NOT (source_type = target_type AND source_id = target_id))
            );
            CREATE UNIQUE INDEX crm_relations_edge_uq ON crm.crm_relations (company_id, source_type, source_id, relation_type, target_type, target_id) WHERE archived_at IS NULL;
            CREATE INDEX crm_relations_reverse_idx ON crm.crm_relations (company_id, target_type, target_id);
            SQL);
    }

    private function applyPolicies(Connection $db, string $table): void
    {
        $account = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
        $active = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        $visible = "company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])";
        $read = match ($table) {
            'crm_relation_defs' => "(company_id IS NULL OR $visible)",
            'crm_deals' => "($visible OR EXISTS (SELECT 1 FROM crm.crm_entity_shares s
                WHERE s.entity_type = 'deal' AND s.entity_id = crm_deals.id AND s.owner_company_id = crm_deals.company_id
                AND s.shared_with_company_id = $active AND (s.expires_at IS NULL OR s.expires_at > pg_catalog.clock_timestamp())))",
            default => $visible,
        };
        $write = "$account AND company_id = $active AND $visible";
        $system = "(SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
        $runtime = 'crm_core_runtime, crm_core_worker';
        $maintenance = 'crm_core_maintenance, crm_core_migrator';
        $db->unprepared(<<<SQL
            ALTER TABLE crm.$table ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.$table FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.$table FROM PUBLIC, $runtime, $maintenance;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.$table TO $runtime, $maintenance;
            GRANT MAINTAIN ON TABLE crm.$table TO crm_core_maintenance;
            CREATE POLICY p_{$table}_select ON crm.$table FOR SELECT TO $runtime USING ($account AND $read);
            CREATE POLICY p_{$table}_insert ON crm.$table FOR INSERT TO $runtime WITH CHECK ($write);
            CREATE POLICY p_{$table}_update ON crm.$table FOR UPDATE TO $runtime USING ($write) WITH CHECK ($write);
            CREATE POLICY p_{$table}_delete ON crm.$table FOR DELETE TO $runtime USING ($write);
            CREATE POLICY p_{$table}_system_select ON crm.$table FOR SELECT TO $maintenance USING ($system);
            CREATE POLICY p_{$table}_system_insert ON crm.$table FOR INSERT TO $maintenance WITH CHECK ($system);
            CREATE POLICY p_{$table}_system_update ON crm.$table FOR UPDATE TO $maintenance USING ($system) WITH CHECK ($system);
            CREATE POLICY p_{$table}_system_delete ON crm.$table FOR DELETE TO $maintenance USING ($system);
            SQL);
    }

    private function protectSalesState(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION crm.guard_sales_state() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, crm, pg_temp AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND (NEW.status, NEW.stage_id, NEW.pipeline_id) IS NOT DISTINCT FROM
                    (OLD.status, OLD.stage_id, OLD.pipeline_id) THEN
                    RETURN NEW;
                END IF;
                IF COALESCE(pg_catalog.current_setting('flexcrm.fsm_guard_token', true), '') = '' AND
                    (TG_OP = 'UPDATE' OR NEW.status <> TG_ARGV[0]) THEN
                    RAISE EXCEPTION 'crm_state_machine_required' USING ERRCODE = '42501';
                END IF;
                IF NOT EXISTS (
                    SELECT 1 FROM crm.crm_stages s JOIN crm.crm_pipelines p ON p.id = s.pipeline_id
                    WHERE s.id = NEW.stage_id AND p.id = NEW.pipeline_id AND p.entity_type IN (TG_ARGV[1], 'both')
                    AND (p.company_id IS NULL OR p.company_id = NEW.company_id)
                    AND p.archived_at IS NULL AND s.archived_at IS NULL
                ) THEN
                    RAISE EXCEPTION 'crm_stage_pipeline_mismatch' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            REVOKE ALL ON FUNCTION crm.guard_sales_state() FROM PUBLIC;
            CREATE TRIGGER crm_requests_state_guard BEFORE INSERT OR UPDATE OF status, stage_id, pipeline_id ON crm.crm_requests
                FOR EACH ROW EXECUTE FUNCTION crm.guard_sales_state('new', 'request');
            CREATE TRIGGER crm_leads_state_guard BEFORE INSERT OR UPDATE OF status, stage_id, pipeline_id ON crm.crm_leads
                FOR EACH ROW EXECUTE FUNCTION crm.guard_sales_state('open', 'lead');
            CREATE TRIGGER crm_deals_state_guard BEFORE INSERT OR UPDATE OF status, stage_id, pipeline_id ON crm.crm_deals
                FOR EACH ROW EXECUTE FUNCTION crm.guard_sales_state('open', 'deal');
            CREATE FUNCTION crm.guard_deal_fx() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            BEGIN
                IF (OLD.commerz_order_id IS NOT NULL AND NEW.commerz_order_id IS DISTINCT FROM OLD.commerz_order_id)
                    OR (OLD.fx_snapshot_locked AND (NOT NEW.fx_snapshot_locked OR
                        (NEW.currency, NEW.base_currency, NEW.fx_rate, NEW.fx_rate_source, NEW.fx_rate_as_of) IS DISTINCT FROM
                        (OLD.currency, OLD.base_currency, OLD.fx_rate, OLD.fx_rate_source, OLD.fx_rate_as_of))) THEN
                    RAISE EXCEPTION 'crm_fx_snapshot_locked' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            REVOKE ALL ON FUNCTION crm.guard_deal_fx() FROM PUBLIC;
            CREATE TRIGGER crm_deals_fx_guard BEFORE UPDATE ON crm.crm_deals FOR EACH ROW EXECUTE FUNCTION crm.guard_deal_fx();
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = $this->connection();
        $tables = implode(', ', array_map(static fn (string $table): string => 'crm.'.$table, self::TABLES));
        $db->unprepared("DROP TABLE $tables; DROP FUNCTION crm.guard_sales_state(); DROP FUNCTION crm.guard_deal_fx(); RESET ROLE");
    }
};
