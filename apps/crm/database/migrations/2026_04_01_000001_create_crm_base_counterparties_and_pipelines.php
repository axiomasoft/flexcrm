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



    private function connection(): Connection
    {
        $db = DB::connection($this->getConnection());
        if ($db->transactionLevel() !== 1 || !$db->scalar(
            "SELECT pg_catalog.current_setting('server_version_num')::int / 10000 = 19", [], false,
        )) {
            throw new RuntimeException('CRM base migration requires a PostgreSQL 19 transaction.');
        }

        return $db;
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = $this->connection();
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            DO $$
            BEGIN
                IF pg_catalog.to_regnamespace('crm') IS NULL THEN
                    CREATE SCHEMA crm AUTHORIZATION crm_core_owner;
                END IF;
            END
            $$;
            SET LOCAL ROLE crm_core_owner;
            SET LOCAL search_path = pg_catalog, crm, ext, pg_temp;
            REVOKE ALL ON SCHEMA crm FROM PUBLIC;
            GRANT USAGE ON SCHEMA crm TO crm_core_runtime, crm_core_worker, crm_core_migrator, crm_core_maintenance,
                flexcrm_archiver, flexcrm_replicator;
            GRANT SELECT ON ALL TABLES IN SCHEMA crm TO flexcrm_archiver, flexcrm_replicator;
            GRANT SELECT ON ALL SEQUENCES IN SCHEMA crm TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA crm GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA crm GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            CREATE FUNCTION crm.advisory_key(p_ns text, p_key text) RETURNS bigint
                LANGUAGE sql IMMUTABLE STRICT PARALLEL SAFE
                RETURN ('x' || pg_catalog.substr(pg_catalog.md5(p_ns || ':' || p_key), 1, 16))::bit(64)::bigint;
            REVOKE ALL ON FUNCTION crm.advisory_key(text, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION crm.advisory_key(text, text) TO crm_core_runtime, crm_core_worker;
            SQL);

        $this->createCatalogTables($db);
        $this->createCounterpartyTables($db);
        $this->createRelationshipTables($db);
        $this->createParentSyncTriggers($db);
        $this->applyCatalogPolicies($db);
        $this->applyCounterpartyPolicies($db);
        $this->applyRelationshipPolicies($db);

        $db->unprepared('RESET ROLE');
    }

    private function createCatalogTables(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE crm.crm_settings (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                setting_key varchar(80) NOT NULL,
                setting_value jsonb NOT NULL,
                updated_by uuid,
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (company_id, setting_key)
            );
            CREATE TABLE crm.crm_idempotency_keys (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                command_scope varchar(64) NOT NULL,
                idempotency_key varchar(128) NOT NULL,
                input_hash varchar(96) NOT NULL CHECK (input_hash ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
                http_status smallint NOT NULL CHECK (http_status BETWEEN 100 AND 599),
                response_payload jsonb NOT NULL,
                expires_at timestamptz NOT NULL,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (company_id, command_scope, idempotency_key)
            );
            CREATE INDEX crm_idempotency_expiry_idx ON crm.crm_idempotency_keys (expires_at);
            CREATE TABLE crm.crm_sources (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid,
                code varchar(64) NOT NULL,
                name varchar(120) NOT NULL,
                channel_category varchar(32) NOT NULL CHECK (channel_category IN
                    ('web_form','widget','email','messenger','telephony','api','internal','vertical','manual','other')),
                is_active boolean NOT NULL DEFAULT true,
                sort_order int NOT NULL DEFAULT 0,
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp()
            );
            CREATE UNIQUE INDEX crm_sources_code_uq ON crm.crm_sources (company_id, code) NULLS NOT DISTINCT WHERE archived_at IS NULL;
            CREATE TABLE crm.crm_lost_reasons (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid,
                entity_scope varchar(16) NOT NULL CHECK (entity_scope IN ('all','request','lead','deal')),
                code varchar(64) NOT NULL,
                name varchar(160) NOT NULL,
                is_active boolean NOT NULL DEFAULT true,
                sort_order int NOT NULL DEFAULT 0,
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp()
            );
            CREATE UNIQUE INDEX crm_lost_reasons_code_uq ON crm.crm_lost_reasons (company_id, entity_scope, code) NULLS NOT DISTINCT WHERE archived_at IS NULL;
            CREATE TABLE crm.crm_pipelines (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid,
                entity_type varchar(16) NOT NULL CHECK (entity_type IN ('request','lead','deal','both')),
                code varchar(64) NOT NULL,
                name varchar(160) NOT NULL,
                is_default boolean NOT NULL DEFAULT false,
                transition_mode varchar(24) NOT NULL DEFAULT 'free' CHECK (transition_mode IN ('free','sequential_forward','strict_graph')),
                allow_reopen boolean NOT NULL DEFAULT false,
                default_currency char(3) NOT NULL DEFAULT 'RUB',
                sort_order int NOT NULL DEFAULT 0,
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp()
            );
            CREATE UNIQUE INDEX crm_pipelines_code_uq ON crm.crm_pipelines (company_id, entity_type, code) NULLS NOT DISTINCT WHERE archived_at IS NULL;
            CREATE UNIQUE INDEX crm_pipelines_default_uq ON crm.crm_pipelines (company_id, entity_type) NULLS NOT DISTINCT WHERE is_default AND archived_at IS NULL;
            CREATE TABLE crm.crm_stages (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid,
                pipeline_id uuid NOT NULL REFERENCES crm.crm_pipelines(id) ON DELETE RESTRICT,
                code varchar(64) NOT NULL,
                name varchar(160) NOT NULL,
                semantics varchar(16) NOT NULL CHECK (semantics IN ('open','won','lost')),
                win_probability smallint NOT NULL CHECK (win_probability BETWEEN 0 AND 100),
                default_forecast_category varchar(16) NOT NULL CHECK (default_forecast_category IN ('pipeline','best_case','commit','closed_won','omitted')),
                rotten_enabled boolean NOT NULL DEFAULT false,
                rotten_mode varchar(16) CHECK (rotten_mode IN ('stage_dwell','no_activity','combined')),
                rotten_after_business_hours int CHECK (rotten_after_business_hours > 0),
                max_stage_dwell_business_hours int CHECK (max_stage_dwell_business_hours > 0),
                allowed_next_stage_ids uuid[] NOT NULL DEFAULT '{}',
                gate_config jsonb NOT NULL DEFAULT '{}',
                sort_order int NOT NULL DEFAULT 0,
                color_hex char(7) CHECK (color_hex ~ '^#[0-9A-Fa-f]{6}$'),
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CHECK (semantics <> 'won' OR (win_probability = 100 AND default_forecast_category = 'closed_won')),
                CHECK (semantics <> 'lost' OR (win_probability = 0 AND default_forecast_category = 'omitted'))
            );
            CREATE UNIQUE INDEX crm_stages_code_uq ON crm.crm_stages (pipeline_id, code) WHERE archived_at IS NULL;
            CREATE INDEX crm_stages_order_idx ON crm.crm_stages (company_id, pipeline_id, sort_order);
            SQL);
    }

    private function createCounterpartyTables(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE crm.crm_companies (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid,
                is_holding_master boolean NOT NULL DEFAULT false,
                parent_company_id uuid REFERENCES crm.crm_companies(id),
                root_company_id uuid REFERENCES crm.crm_companies(id),
                hierarchy_path ext.ltree,
                entity_kind varchar(16) NOT NULL CHECK (entity_kind IN ('rf_org','rf_ip','foreign','individual','other')),
                name varchar(380) NOT NULL,
                normalized_name varchar(380) NOT NULL,
                inn varchar(12),
                kpp varchar(9) CHECK (kpp COLLATE "C" ~ '^[0-9]{4}[0-9A-Z]{2}[0-9]{3}$'),
                ogrn varchar(15),
                foreign_tax_id varchar(64),
                country_iso2 char(2),
                domain_root varchar(253),
                primary_phone varchar(64),
                primary_email varchar(320),
                industry_code varchar(32),
                owner_id uuid,
                owner_department_id uuid,
                holding_counterparty_key varchar(128),
                custom_fields jsonb NOT NULL DEFAULT '{}',
                merged_into_id uuid REFERENCES crm.crm_companies(id),
                version int NOT NULL DEFAULT 1 CHECK (version > 0),
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CHECK (is_holding_master = (company_id IS NULL)),
                CHECK (id <> parent_company_id),
                CHECK (id <> merged_into_id),
                UNIQUE (company_id, id)
            );
            CREATE INDEX crm_companies_inn_idx ON crm.crm_companies (company_id, inn) WHERE archived_at IS NULL;
            CREATE INDEX crm_companies_inn_kpp_idx ON crm.crm_companies (company_id, inn, kpp) WHERE archived_at IS NULL;
            CREATE INDEX crm_companies_ogrn_idx ON crm.crm_companies (company_id, ogrn) WHERE archived_at IS NULL;
            CREATE INDEX crm_companies_domain_idx ON crm.crm_companies (company_id, domain_root) WHERE archived_at IS NULL;
            CREATE INDEX crm_companies_owner_idx ON crm.crm_companies (company_id, owner_id, updated_at DESC);
            CREATE INDEX crm_companies_department_idx ON crm.crm_companies (company_id, owner_department_id, updated_at DESC);
            CREATE INDEX crm_companies_hierarchy_idx ON crm.crm_companies USING gist (hierarchy_path ext.gist_ltree_ops(siglen=64));
            CREATE INDEX crm_companies_name_idx ON crm.crm_companies USING gin (normalized_name ext.gin_trgm_ops) WITH (fastupdate=on, gin_pending_list_limit=512);
            ALTER TABLE crm.crm_companies SET (autovacuum_parallel_workers=2);
            CREATE TABLE crm.crm_company_requisites (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid,
                crm_company_id uuid NOT NULL REFERENCES crm.crm_companies(id) ON DELETE CASCADE,
                preset_type varchar(16) NOT NULL CHECK (preset_type IN ('rf_org','rf_ip','foreign')),
                label varchar(160),
                full_legal_name varchar(512) NOT NULL,
                short_legal_name varchar(512),
                inn varchar(12),
                kpp varchar(9) CHECK (kpp COLLATE "C" ~ '^[0-9]{4}[0-9A-Z]{2}[0-9]{3}$'),
                ogrn varchar(15),
                okpo varchar(14),
                tax_regime varchar(24) CHECK (tax_regime IN ('osno','usn_22','usn_10','usn_7','usn_5','usn_exempt','npd','ausn','foreign')),
                default_vat_rate_code varchar(16) CHECK (default_vat_rate_code IN ('vat_22','vat_10','vat_7','vat_5','vat_0','no_vat')),
                edo_operator_code varchar(16),
                edo_participant_id varchar(128),
                legal_address jsonb,
                actual_address jsonb,
                postal_address jsonb,
                signer_full_name varchar(380),
                signer_position varchar(160),
                signer_basis varchar(512),
                is_primary boolean NOT NULL DEFAULT false,
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp()
            );
            CREATE UNIQUE INDEX crm_requisites_primary_uq ON crm.crm_company_requisites (crm_company_id) WHERE is_primary AND archived_at IS NULL;
            CREATE INDEX crm_requisites_company_idx ON crm.crm_company_requisites (company_id, crm_company_id) WHERE archived_at IS NULL;
            CREATE TABLE crm.crm_company_bank_accounts (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid,
                requisite_id uuid NOT NULL REFERENCES crm.crm_company_requisites(id) ON DELETE CASCADE,
                bank_name varchar(380) NOT NULL,
                bik varchar(9),
                corr_account varchar(20),
                settlement_account varchar(34),
                iban varchar(34),
                swift_bic varchar(11),
                currency char(3) NOT NULL DEFAULT 'RUB',
                is_primary boolean NOT NULL DEFAULT false,
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp()
            );
            CREATE UNIQUE INDEX crm_bank_accounts_primary_uq ON crm.crm_company_bank_accounts (requisite_id, currency) WHERE is_primary AND archived_at IS NULL;
            CREATE INDEX crm_bank_accounts_requisite_idx ON crm.crm_company_bank_accounts (company_id, requisite_id);
            CREATE TABLE crm.crm_contacts (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                first_name varchar(126),
                last_name varchar(126),
                middle_name varchar(126),
                full_name varchar(380) NOT NULL,
                normalized_full_name varchar(380) NOT NULL,
                primary_phone varchar(64),
                primary_email varchar(320),
                source_id uuid REFERENCES crm.crm_sources(id),
                owner_id uuid,
                owner_department_id uuid,
                custom_fields jsonb NOT NULL DEFAULT '{}',
                merged_into_id uuid REFERENCES crm.crm_contacts(id),
                version int NOT NULL DEFAULT 1 CHECK (version > 0),
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CHECK (id <> merged_into_id),
                UNIQUE (company_id, id)
            );
            CREATE INDEX crm_contacts_owner_idx ON crm.crm_contacts (company_id, owner_id, updated_at DESC);
            CREATE INDEX crm_contacts_department_idx ON crm.crm_contacts (company_id, owner_department_id, updated_at DESC);
            CREATE INDEX crm_contacts_name_idx ON crm.crm_contacts USING gin (normalized_full_name ext.gin_trgm_ops) WITH (fastupdate=on, gin_pending_list_limit=512);
            ALTER TABLE crm.crm_contacts SET (autovacuum_parallel_workers=2);
            SQL);
    }

    private function createRelationshipTables(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE crm.crm_contact_company (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                crm_contact_id uuid NOT NULL,
                crm_company_id uuid NOT NULL,
                role_label varchar(160),
                position_title varchar(160),
                department_name varchar(160),
                is_primary boolean NOT NULL DEFAULT false,
                is_active boolean NOT NULL DEFAULT true,
                started_at date,
                ended_at date,
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CHECK (ended_at >= started_at),
                FOREIGN KEY (company_id, crm_contact_id) REFERENCES crm.crm_contacts(company_id, id) ON DELETE CASCADE,
                FOREIGN KEY (company_id, crm_company_id) REFERENCES crm.crm_companies(company_id, id) ON DELETE CASCADE
            );
            CREATE UNIQUE INDEX crm_contact_company_pair_uq ON crm.crm_contact_company (company_id, crm_contact_id, crm_company_id) WHERE archived_at IS NULL;
            CREATE UNIQUE INDEX crm_contact_company_primary_uq ON crm.crm_contact_company (company_id, crm_contact_id) WHERE is_primary AND archived_at IS NULL;
            CREATE INDEX crm_contact_company_reverse_idx ON crm.crm_contact_company (company_id, crm_company_id, crm_contact_id);
            CREATE TABLE crm.crm_contact_channels (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                owner_type varchar(8) NOT NULL CHECK (owner_type IN ('company','contact')),
                owner_id uuid NOT NULL,
                channel_type varchar(16) NOT NULL CHECK (channel_type IN ('phone','email','telegram','whatsapp','vk','max','website','other')),
                raw_value varchar(320) NOT NULL,
                normalized_value varchar(320) NOT NULL,
                domain_root varchar(253),
                label varchar(160),
                is_primary boolean NOT NULL DEFAULT false,
                is_verified boolean NOT NULL DEFAULT false,
                opt_out_at timestamptz,
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp()
            );
            CREATE UNIQUE INDEX crm_channels_owner_uq ON crm.crm_contact_channels (company_id, owner_type, owner_id, channel_type, normalized_value) WHERE archived_at IS NULL;
            CREATE INDEX crm_channels_match_idx ON crm.crm_contact_channels (company_id, channel_type, normalized_value) INCLUDE (owner_type, owner_id, is_primary) WHERE archived_at IS NULL;
            CREATE TABLE crm.crm_entity_shares (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                owner_company_id uuid NOT NULL,
                shared_with_company_id uuid NOT NULL,
                entity_type varchar(8) NOT NULL CHECK (entity_type IN ('company','contact','deal')),
                entity_id uuid NOT NULL,
                access_level varchar(16) NOT NULL CHECK (access_level IN ('read','collaborate')),
                granted_by uuid NOT NULL,
                expires_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CHECK (owner_company_id <> shared_with_company_id),
                UNIQUE (owner_company_id, shared_with_company_id, entity_type, entity_id)
            );
            CREATE INDEX crm_shares_receiver_idx ON crm.crm_entity_shares (shared_with_company_id, entity_type, entity_id);
            CREATE TABLE crm.crm_duplicate_candidates (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                entity_type varchar(8) NOT NULL CHECK (entity_type IN ('company','contact')),
                left_entity_id uuid NOT NULL,
                right_entity_id uuid NOT NULL,
                match_score smallint NOT NULL CHECK (match_score BETWEEN 0 AND 100),
                match_band varchar(16) NOT NULL,
                matched_signals jsonb NOT NULL CHECK (jsonb_typeof(matched_signals) = 'array'),
                status varchar(16) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','dismissed','merged')),
                resolved_by uuid,
                resolved_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CHECK (left_entity_id < right_entity_id),
                UNIQUE (company_id, entity_type, left_entity_id, right_entity_id)
            );
            CREATE INDEX crm_duplicate_pending_idx ON crm.crm_duplicate_candidates (company_id, entity_type, match_score DESC) WHERE status = 'pending';
            CREATE TABLE crm.crm_merge_audit (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                entity_type varchar(8) NOT NULL CHECK (entity_type IN ('company','contact')),
                survivor_id uuid NOT NULL,
                victim_id uuid NOT NULL,
                field_resolution_jsonb jsonb NOT NULL DEFAULT '{}',
                survivor_before_jsonb jsonb NOT NULL,
                victim_before_jsonb jsonb NOT NULL,
                reassigned_refs_jsonb jsonb NOT NULL DEFAULT '{}',
                merged_by uuid NOT NULL,
                merged_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CHECK (survivor_id <> victim_id),
                UNIQUE (company_id, entity_type, victim_id)
            );
            CREATE INDEX crm_merge_audit_survivor_idx ON crm.crm_merge_audit (company_id, entity_type, survivor_id);
            SQL);
    }

    private function createParentSyncTriggers(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION crm.trg_stages_match_pipeline_company() RETURNS trigger LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp AS $$
            DECLARE parent_company uuid;
            BEGIN
                SELECT company_id INTO parent_company FROM crm.crm_pipelines WHERE id = NEW.pipeline_id FOR SHARE;
                IF NOT FOUND OR NEW.company_id IS DISTINCT FROM parent_company THEN
                    RAISE EXCEPTION 'CRM stage pipeline company mismatch' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            REVOKE ALL ON FUNCTION crm.trg_stages_match_pipeline_company() FROM PUBLIC;
            CREATE TRIGGER trg_stages_match_pipeline_company BEFORE INSERT OR UPDATE ON crm.crm_stages
                FOR EACH ROW EXECUTE FUNCTION crm.trg_stages_match_pipeline_company();

            CREATE FUNCTION crm.trg_req_match_company() RETURNS trigger LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp AS $$
            DECLARE parent_company uuid;
            BEGIN
                SELECT company_id INTO parent_company FROM crm.crm_companies WHERE id = NEW.crm_company_id FOR SHARE;
                IF NOT FOUND OR NEW.company_id IS DISTINCT FROM parent_company THEN
                    RAISE EXCEPTION 'CRM requisite company mismatch' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            REVOKE ALL ON FUNCTION crm.trg_req_match_company() FROM PUBLIC;
            CREATE TRIGGER trg_req_match_company BEFORE INSERT OR UPDATE ON crm.crm_company_requisites
                FOR EACH ROW EXECUTE FUNCTION crm.trg_req_match_company();

            CREATE FUNCTION crm.trg_bank_match_req() RETURNS trigger LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp AS $$
            DECLARE parent_company uuid;
            BEGIN
                SELECT company_id INTO parent_company FROM crm.crm_company_requisites WHERE id = NEW.requisite_id FOR SHARE;
                IF NOT FOUND OR NEW.company_id IS DISTINCT FROM parent_company THEN
                    RAISE EXCEPTION 'CRM bank account requisite company mismatch' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            REVOKE ALL ON FUNCTION crm.trg_bank_match_req() FROM PUBLIC;
            CREATE TRIGGER trg_bank_match_req BEFORE INSERT OR UPDATE ON crm.crm_company_bank_accounts
                FOR EACH ROW EXECUTE FUNCTION crm.trg_bank_match_req();
            SQL);
    }

    private function applyCatalogPolicies(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_settings ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_settings FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_settings FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_settings TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_settings_select ON crm.crm_settings FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_settings_insert ON crm.crm_settings FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_settings_update ON crm.crm_settings FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_settings_delete ON crm.crm_settings FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_settings_system_select ON crm.crm_settings FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_settings_system_insert ON crm.crm_settings FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_settings_system_update ON crm.crm_settings FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_settings_system_delete ON crm.crm_settings FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            ALTER TABLE crm.crm_idempotency_keys ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_idempotency_keys FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_idempotency_keys FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_idempotency_keys TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_idempotency_keys_select ON crm.crm_idempotency_keys FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_idempotency_keys_insert ON crm.crm_idempotency_keys FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_idempotency_keys_update ON crm.crm_idempotency_keys FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_idempotency_keys_delete ON crm.crm_idempotency_keys FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_idempotency_keys_system_select ON crm.crm_idempotency_keys FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_idempotency_keys_system_insert ON crm.crm_idempotency_keys FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_idempotency_keys_system_update ON crm.crm_idempotency_keys FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_idempotency_keys_system_delete ON crm.crm_idempotency_keys FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            ALTER TABLE crm.crm_sources ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_sources FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_sources FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_sources TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_sources_select ON crm.crm_sources FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND (company_id IS NULL OR company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[])));
            CREATE POLICY p_crm_sources_insert ON crm.crm_sources FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_sources_update ON crm.crm_sources FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_sources_delete ON crm.crm_sources FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_sources_system_select ON crm.crm_sources FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_sources_system_insert ON crm.crm_sources FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_sources_system_update ON crm.crm_sources FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_sources_system_delete ON crm.crm_sources FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            ALTER TABLE crm.crm_lost_reasons ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_lost_reasons FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_lost_reasons FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_lost_reasons TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_lost_reasons_select ON crm.crm_lost_reasons FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND (company_id IS NULL OR company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[])));
            CREATE POLICY p_crm_lost_reasons_insert ON crm.crm_lost_reasons FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_lost_reasons_update ON crm.crm_lost_reasons FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_lost_reasons_delete ON crm.crm_lost_reasons FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_lost_reasons_system_select ON crm.crm_lost_reasons FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_lost_reasons_system_insert ON crm.crm_lost_reasons FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_lost_reasons_system_update ON crm.crm_lost_reasons FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_lost_reasons_system_delete ON crm.crm_lost_reasons FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            ALTER TABLE crm.crm_pipelines ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_pipelines FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_pipelines FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_pipelines TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_pipelines_select ON crm.crm_pipelines FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND (company_id IS NULL OR company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[])));
            CREATE POLICY p_crm_pipelines_insert ON crm.crm_pipelines FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_pipelines_update ON crm.crm_pipelines FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_pipelines_delete ON crm.crm_pipelines FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_pipelines_system_select ON crm.crm_pipelines FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_pipelines_system_insert ON crm.crm_pipelines FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_pipelines_system_update ON crm.crm_pipelines FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_pipelines_system_delete ON crm.crm_pipelines FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            ALTER TABLE crm.crm_stages ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_stages FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_stages FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_stages TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_stages_select ON crm.crm_stages FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND (company_id IS NULL OR company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[])));
            CREATE POLICY p_crm_stages_insert ON crm.crm_stages FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_stages_update ON crm.crm_stages FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_stages_delete ON crm.crm_stages FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_stages_system_select ON crm.crm_stages FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_stages_system_insert ON crm.crm_stages FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_stages_system_update ON crm.crm_stages FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_stages_system_delete ON crm.crm_stages FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
    }

    private function applyCounterpartyPolicies(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_companies ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_companies FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_companies FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_companies TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_companies_select ON crm.crm_companies FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND (
                    company_id IS NULL
                    OR company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[])
                    OR EXISTS (
                        SELECT 1 FROM crm.crm_entity_shares AS share
                        WHERE share.entity_type = 'company' AND share.entity_id = crm_companies.id
                            AND share.owner_company_id = crm_companies.company_id
                            AND share.shared_with_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                            AND (share.expires_at IS NULL OR share.expires_at > pg_catalog.clock_timestamp())
                    )
                ));
            CREATE POLICY p_crm_companies_insert ON crm.crm_companies FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_companies_update ON crm.crm_companies FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_companies_delete ON crm.crm_companies FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_companies_system_select ON crm.crm_companies FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_companies_system_insert ON crm.crm_companies FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_companies_system_update ON crm.crm_companies FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_companies_system_delete ON crm.crm_companies FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            ALTER TABLE crm.crm_company_requisites ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_company_requisites FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_company_requisites FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_company_requisites TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_company_requisites_select ON crm.crm_company_requisites FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND (company_id IS NULL OR company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[])));
            CREATE POLICY p_crm_company_requisites_insert ON crm.crm_company_requisites FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_company_requisites_update ON crm.crm_company_requisites FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_company_requisites_delete ON crm.crm_company_requisites FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_company_requisites_system_select ON crm.crm_company_requisites FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_company_requisites_system_insert ON crm.crm_company_requisites FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_company_requisites_system_update ON crm.crm_company_requisites FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_company_requisites_system_delete ON crm.crm_company_requisites FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            ALTER TABLE crm.crm_company_bank_accounts ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_company_bank_accounts FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_company_bank_accounts FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_company_bank_accounts TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_company_bank_accounts_select ON crm.crm_company_bank_accounts FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND (company_id IS NULL OR company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[])));
            CREATE POLICY p_crm_company_bank_accounts_insert ON crm.crm_company_bank_accounts FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_company_bank_accounts_update ON crm.crm_company_bank_accounts FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_company_bank_accounts_delete ON crm.crm_company_bank_accounts FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_company_bank_accounts_system_select ON crm.crm_company_bank_accounts FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_company_bank_accounts_system_insert ON crm.crm_company_bank_accounts FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_company_bank_accounts_system_update ON crm.crm_company_bank_accounts FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_company_bank_accounts_system_delete ON crm.crm_company_bank_accounts FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            ALTER TABLE crm.crm_contacts ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_contacts FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_contacts FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_contacts TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_contacts_select ON crm.crm_contacts FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND (
                    company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[])
                    OR EXISTS (
                        SELECT 1 FROM crm.crm_entity_shares AS share
                        WHERE share.entity_type = 'contact' AND share.entity_id = crm_contacts.id
                            AND share.owner_company_id = crm_contacts.company_id
                            AND share.shared_with_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                            AND (share.expires_at IS NULL OR share.expires_at > pg_catalog.clock_timestamp())
                    )
                ));
            CREATE POLICY p_crm_contacts_insert ON crm.crm_contacts FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_contacts_update ON crm.crm_contacts FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_contacts_delete ON crm.crm_contacts FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_contacts_system_select ON crm.crm_contacts FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_contacts_system_insert ON crm.crm_contacts FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_contacts_system_update ON crm.crm_contacts FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_contacts_system_delete ON crm.crm_contacts FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
    }

    private function applyRelationshipPolicies(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_contact_company ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_contact_company FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_contact_company FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_contact_company TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_contact_company_select ON crm.crm_contact_company FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_contact_company_insert ON crm.crm_contact_company FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_contact_company_update ON crm.crm_contact_company FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_contact_company_delete ON crm.crm_contact_company FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_contact_company_system_select ON crm.crm_contact_company FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_contact_company_system_insert ON crm.crm_contact_company FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_contact_company_system_update ON crm.crm_contact_company FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_contact_company_system_delete ON crm.crm_contact_company FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            ALTER TABLE crm.crm_contact_channels ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_contact_channels FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_contact_channels FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_contact_channels TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_contact_channels_select ON crm.crm_contact_channels FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_contact_channels_insert ON crm.crm_contact_channels FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_contact_channels_update ON crm.crm_contact_channels FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_contact_channels_delete ON crm.crm_contact_channels FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_contact_channels_system_select ON crm.crm_contact_channels FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_contact_channels_system_insert ON crm.crm_contact_channels FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_contact_channels_system_update ON crm.crm_contact_channels FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_contact_channels_system_delete ON crm.crm_contact_channels FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            ALTER TABLE crm.crm_entity_shares ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_entity_shares FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_entity_shares FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_entity_shares TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_entity_shares_select ON crm.crm_entity_shares FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND (
                    owner_company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[])
                    OR shared_with_company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[])
                ));
            CREATE POLICY p_crm_entity_shares_insert ON crm.crm_entity_shares FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND owner_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND owner_company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_entity_shares_update ON crm.crm_entity_shares FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND owner_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND owner_company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND owner_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND owner_company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_entity_shares_delete ON crm.crm_entity_shares FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND owner_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND owner_company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_entity_shares_system_select ON crm.crm_entity_shares FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_entity_shares_system_insert ON crm.crm_entity_shares FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_entity_shares_system_update ON crm.crm_entity_shares FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_entity_shares_system_delete ON crm.crm_entity_shares FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            ALTER TABLE crm.crm_duplicate_candidates ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_duplicate_candidates FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_duplicate_candidates FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_duplicate_candidates TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_duplicate_candidates_select ON crm.crm_duplicate_candidates FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_duplicate_candidates_insert ON crm.crm_duplicate_candidates FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_duplicate_candidates_update ON crm.crm_duplicate_candidates FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]))
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_duplicate_candidates_delete ON crm.crm_duplicate_candidates FOR DELETE TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_duplicate_candidates_system_select ON crm.crm_duplicate_candidates FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_duplicate_candidates_system_insert ON crm.crm_duplicate_candidates FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_duplicate_candidates_system_update ON crm.crm_duplicate_candidates FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_duplicate_candidates_system_delete ON crm.crm_duplicate_candidates FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            ALTER TABLE crm.crm_merge_audit ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_merge_audit FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_merge_audit FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            GRANT SELECT, INSERT ON crm.crm_merge_audit TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;
            CREATE POLICY p_crm_merge_audit_select ON crm.crm_merge_audit FOR SELECT TO crm_core_runtime, crm_core_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_merge_audit_insert ON crm.crm_merge_audit FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND company_id = ANY (((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]))::uuid[]));
            CREATE POLICY p_crm_merge_audit_update ON crm.crm_merge_audit FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (false AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL)
                WITH CHECK (false AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL);
            CREATE POLICY p_crm_merge_audit_delete ON crm.crm_merge_audit FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (false AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL);
            CREATE POLICY p_crm_merge_audit_system_select ON crm.crm_merge_audit FOR SELECT TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_merge_audit_system_insert ON crm.crm_merge_audit FOR INSERT TO crm_core_maintenance, crm_core_migrator WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_merge_audit_system_update ON crm.crm_merge_audit FOR UPDATE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system') WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY p_crm_merge_audit_system_delete ON crm.crm_merge_audit FOR DELETE TO crm_core_maintenance, crm_core_migrator USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            GRANT MAINTAIN ON ALL TABLES IN SCHEMA crm TO crm_core_maintenance;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = $this->connection();
        $db->unprepared(<<<'SQL'
            SET LOCAL ROLE crm_core_owner;
            DROP TABLE crm.crm_merge_audit, crm.crm_duplicate_candidates, crm.crm_entity_shares,
                crm.crm_contact_channels, crm.crm_contact_company, crm.crm_contacts,
                crm.crm_company_bank_accounts, crm.crm_company_requisites, crm.crm_companies,
                crm.crm_stages, crm.crm_pipelines, crm.crm_lost_reasons, crm.crm_sources,
                crm.crm_idempotency_keys, crm.crm_settings;
            DROP FUNCTION crm.trg_bank_match_req(), crm.trg_req_match_company(),
                crm.trg_stages_match_pipeline_company(), crm.advisory_key(text, text);
            RESET ROLE;
            SQL);
    }
};
