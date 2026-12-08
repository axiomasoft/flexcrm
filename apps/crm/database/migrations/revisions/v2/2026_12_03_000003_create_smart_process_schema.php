<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E5.5 — `smart_process` schema of the SmartProcesses & ConstructorSDK module
 * (ADR-N11, ADR-N14, ADR-N19, CF-06, CF-08, CF-09, CF-19).
 *
 * Physical tables (0 runtime DDL, 0 cross-schema FKs):
 *  1. `smart_process.process_types`
 *  2. `smart_process.pipelines`
 *  3. `smart_process.stages`
 *  4. `smart_process.records`
 *  5. `smart_process.custom_field_definitions`
 *  6. `smart_process.custom_field_options`
 *  7. `smart_process.custom_field_fls_policies`
 *  8. `smart_process.custom_field_index_entries` (leakproof typed sidecar, autovacuum_parallel_workers = 4)
 *  9. `smart_process.custom_field_unique_values` (SHA-256 norm_hash uniqueness sidecar)
 * 10. `smart_process.custom_field_entity_refs`   (polymorphic reverse reference sidecar)
 * 11. `smart_process.card_layouts`               (UNIQUE NULLS NOT DISTINCT)
 * 12. `smart_process.blueprints`                 (task_template / project_template)
 *
 * Every table receives ENABLE + FORCE RLS and 4 command-specific InitPlan policies via RlsPolicyBuilder (S08).
 */
return new class extends FlexTenantMigration
{
    private const array TABLES = [
        'process_types',
        'pipelines',
        'stages',
        'records',
        'custom_field_definitions',
        'custom_field_options',
        'custom_field_fls_policies',
        'custom_field_index_entries',
        'custom_field_unique_values',
        'custom_field_entity_refs',
        'card_layouts',
        'blueprints',
    ];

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
        return 'smart_process';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS smart_process AUTHORIZATION crm_core_owner;
            REVOKE ALL ON SCHEMA smart_process FROM PUBLIC;
            GRANT USAGE ON SCHEMA smart_process
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator, flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA smart_process
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA smart_process
                GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            SET LOCAL ROLE crm_core_migrator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA smart_process
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA smart_process
                GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            SET LOCAL ROLE crm_core_owner;

            -- Preserve legacy tasks.proc_records table if seq 51 already moved it to smart_process.records;
            -- PostgreSQL rebinds the tasks.proc_records security_invoker view by relation OID automatically.
            DO $$
            BEGIN
                IF pg_catalog.to_regclass('smart_process.records') IS NOT NULL
                   AND pg_catalog.to_regclass('smart_process.legacy_proc_records') IS NULL
                   AND EXISTS (
                       SELECT 1
                       FROM pg_catalog.pg_attribute a
                       WHERE a.attrelid = 'smart_process.records'::regclass
                         AND a.attname = 'entity_def_id'
                         AND NOT a.attisdropped
                   )
                THEN
                    ALTER TABLE smart_process.records RENAME TO legacy_proc_records;
                END IF;
            END $$;

            -- 1. smart_process.process_types
            CREATE TABLE IF NOT EXISTS smart_process.process_types (
                id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id      uuid        NOT NULL,
                slug            text        COLLATE "C" NOT NULL
                    CHECK (slug ~ '^[a-z][a-z0-9_]{1,39}$'),
                entity_type_key text        COLLATE "C" NOT NULL
                    CHECK (entity_type_key = ('sp.' || slug)),
                title           text        NOT NULL CHECK (pg_catalog.length(pg_catalog.btrim(title)) BETWEEN 1 AND 120),
                schema_version  integer     NOT NULL DEFAULT 1 CHECK (schema_version >= 1),
                created_at      timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at      timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CONSTRAINT uq_sp_process_types_slug UNIQUE (company_id, slug),
                CONSTRAINT uq_sp_process_types_entity_key UNIQUE (company_id, entity_type_key)
            );
            CREATE INDEX IF NOT EXISTS idx_sp_process_types_company
                ON smart_process.process_types (company_id, slug);

            -- 2. smart_process.pipelines
            CREATE TABLE IF NOT EXISTS smart_process.pipelines (
                id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id      uuid        NOT NULL,
                process_type_id uuid        NOT NULL
                    REFERENCES smart_process.process_types(id) ON DELETE CASCADE,
                title           text        NOT NULL CHECK (pg_catalog.length(pg_catalog.btrim(title)) BETWEEN 1 AND 120),
                is_default      boolean     NOT NULL DEFAULT false,
                sort_order      integer     NOT NULL DEFAULT 100,
                created_at      timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX IF NOT EXISTS idx_sp_pipelines_type
                ON smart_process.pipelines (company_id, process_type_id, sort_order);

            -- 3. smart_process.stages
            CREATE TABLE IF NOT EXISTS smart_process.stages (
                id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id       uuid        NOT NULL,
                process_type_id  uuid        NOT NULL
                    REFERENCES smart_process.process_types(id) ON DELETE CASCADE,
                pipeline_id      uuid        NULL
                    REFERENCES smart_process.pipelines(id) ON DELETE CASCADE,
                code             text        COLLATE "C" NOT NULL
                    CHECK (code ~ '^[a-z][a-z0-9_]{0,62}$'),
                title            text        NOT NULL CHECK (pg_catalog.length(pg_catalog.btrim(title)) BETWEEN 1 AND 120),
                sort_order       integer     NOT NULL DEFAULT 100,
                is_terminal      boolean     NOT NULL DEFAULT false,
                stage_gate_rules jsonb       NOT NULL DEFAULT '{}'::jsonb
                    CHECK (pg_catalog.jsonb_typeof(stage_gate_rules) = 'object'),
                CONSTRAINT uq_sp_stages_pipeline_code UNIQUE NULLS NOT DISTINCT (company_id, process_type_id, pipeline_id, code)
            );
            CREATE INDEX IF NOT EXISTS idx_sp_stages_lookup
                ON smart_process.stages (company_id, process_type_id, pipeline_id, sort_order);

            -- 4. smart_process.records
            CREATE TABLE IF NOT EXISTS smart_process.records (
                id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id      uuid        NOT NULL,
                process_type_id uuid        NOT NULL
                    REFERENCES smart_process.process_types(id) ON DELETE RESTRICT,
                pipeline_id     uuid        NULL
                    REFERENCES smart_process.pipelines(id) ON DELETE RESTRICT,
                stage_id        uuid        NULL
                    REFERENCES smart_process.stages(id) ON DELETE RESTRICT,
                owner_user_id   uuid        NOT NULL,
                title           text        NOT NULL CHECK (pg_catalog.length(pg_catalog.btrim(title)) BETWEEN 1 AND 255),
                custom_fields   jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb
                    CHECK (pg_catalog.jsonb_typeof(custom_fields) = 'object'),
                version         integer     NOT NULL DEFAULT 1 CHECK (version >= 1),
                created_at      timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at      timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX IF NOT EXISTS idx_sp_records_company_type_stage
                ON smart_process.records (company_id, process_type_id, stage_id, id);

            -- 5. smart_process.custom_field_definitions (17 canonical CustomFieldType values)
            CREATE TABLE IF NOT EXISTS smart_process.custom_field_definitions (
                id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id      uuid        NOT NULL,
                entity_type_key text        COLLATE "C" NOT NULL
                    CHECK (entity_type_key ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                field_uid       text        COLLATE "C" NOT NULL
                    CHECK (field_uid ~ '^f_[0-9a-z]{8,32}$'),
                field_slug      text        COLLATE "C" NOT NULL
                    CHECK (field_slug ~ '^[a-z][a-z0-9_]{0,62}$'),
                field_type      text        NOT NULL CHECK (field_type IN (
                    'text', 'long_text', 'integer', 'decimal_scaled', 'money', 'boolean',
                    'date', 'datetime', 'date_range', 'enum_single', 'enum_multi',
                    'dictionary_ref', 'user_ref', 'department_ref', 'entity_ref',
                    'vaulter_file', 'formula'
                )),
                decimal_scale   smallint    NULL CHECK (decimal_scale IS NULL OR decimal_scale BETWEEN 0 AND 6),
                dictionary_id   uuid        NULL,
                formula_ast     jsonb       NULL CHECK (formula_ast IS NULL OR pg_catalog.jsonb_typeof(formula_ast) = 'object'),
                is_indexed      boolean     NOT NULL DEFAULT false,
                is_unique       boolean     NOT NULL DEFAULT false,
                is_required     boolean     NOT NULL DEFAULT false,
                config_json     jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb
                    CHECK (pg_catalog.jsonb_typeof(config_json) = 'object'),
                created_at      timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at      timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CONSTRAINT uq_sp_cf_defs_uid  UNIQUE (company_id, entity_type_key, field_uid),
                CONSTRAINT uq_sp_cf_defs_slug UNIQUE (company_id, entity_type_key, field_slug),
                CONSTRAINT chk_sp_cf_decimal_scale CHECK (
                    (field_type = 'decimal_scaled' AND decimal_scale IS NOT NULL)
                    OR (field_type <> 'decimal_scaled' AND decimal_scale IS NULL)
                ),
                CONSTRAINT chk_sp_cf_formula_ast CHECK (
                    (field_type = 'formula' AND formula_ast IS NOT NULL)
                    OR (field_type <> 'formula' AND formula_ast IS NULL)
                ),
                CONSTRAINT chk_sp_cf_unique_requires_indexed CHECK (NOT is_unique OR is_indexed)
            );
            CREATE INDEX IF NOT EXISTS idx_sp_cf_defs_entity
                ON smart_process.custom_field_definitions (company_id, entity_type_key);

            -- 6. smart_process.custom_field_options (<= 200 inline options; > 200 enforces dictionary_ref)
            CREATE TABLE IF NOT EXISTS smart_process.custom_field_options (
                id                  uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id          uuid    NOT NULL,
                field_definition_id uuid    NOT NULL
                    REFERENCES smart_process.custom_field_definitions(id) ON DELETE CASCADE,
                option_key          text    COLLATE "C" NOT NULL
                    CHECK (option_key ~ '^[a-z0-9][a-z0-9_-]{0,63}$'),
                label               text    NOT NULL CHECK (pg_catalog.length(pg_catalog.btrim(label)) BETWEEN 1 AND 120),
                sort_order          integer NOT NULL DEFAULT 0,
                CONSTRAINT uq_sp_cf_options_key UNIQUE (field_definition_id, option_key)
            );
            CREATE INDEX IF NOT EXISTS idx_sp_cf_options_def
                ON smart_process.custom_field_options (company_id, field_definition_id, sort_order);

            -- 7. smart_process.custom_field_fls_policies (4-contour FLS per role)
            CREATE TABLE IF NOT EXISTS smart_process.custom_field_fls_policies (
                id                    uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id            uuid    NOT NULL,
                entity_type_key       text    COLLATE "C" NOT NULL
                    CHECK (entity_type_key ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                field_uid             text    COLLATE "C" NOT NULL
                    CHECK (field_uid ~ '^f_[0-9a-z]{8,32}$'),
                role_id               uuid    NOT NULL,
                read_access           text    NOT NULL CHECK (read_access IN ('visible', 'masked', 'hidden')),
                write_access          text    NOT NULL CHECK (write_access IN ('editable', 'read_only', 'hidden')),
                query_access          text    NOT NULL CHECK (query_access IN ('allowed', 'denied')),
                export_mcp_rag_access text    NOT NULL CHECK (export_mcp_rag_access IN ('visible', 'masked', 'hidden')),
                mask_strategy         text    NULL CHECK (mask_strategy IS NULL OR mask_strategy IN ('phone_last4', 'email_domain', 'inn_tail', 'full')),
                CONSTRAINT uq_sp_cf_fls_role UNIQUE (company_id, entity_type_key, field_uid, role_id)
            );
            CREATE INDEX IF NOT EXISTS idx_sp_cf_fls_lookup
                ON smart_process.custom_field_fls_policies (company_id, entity_type_key, role_id);

            -- 8. smart_process.custom_field_index_entries (leakproof typed sidecar, 0 runtime DDL)
            CREATE TABLE IF NOT EXISTS smart_process.custom_field_index_entries (
                id              uuid          PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id      uuid          NOT NULL,
                entity_type_key text          COLLATE "C" NOT NULL
                    CHECK (entity_type_key ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                entity_id       uuid          NOT NULL,
                field_uid       text          COLLATE "C" NOT NULL
                    CHECK (field_uid ~ '^f_[0-9a-z]{8,32}$'),
                array_ord       integer       NOT NULL DEFAULT 0 CHECK (array_ord >= 0),
                val_text        text          COLLATE "C" NULL,
                val_num         bigint        NULL,
                val_decimal     numeric(24,6) NULL,
                currency_code   char(3)       NULL CHECK (currency_code IS NULL OR currency_code ~ '^[A-Z]{3}$'),
                val_ts          timestamptz   NULL,
                val_range       tstzrange     NULL,
                val_uuid        uuid          NULL,
                val_bool        boolean       NULL,
                CONSTRAINT uq_sp_cf_idx_entry UNIQUE (company_id, entity_type_key, entity_id, field_uid, array_ord)
            ) WITH (autovacuum_parallel_workers = 4);

            CREATE INDEX IF NOT EXISTS idx_sp_cf_idx_entity
                ON smart_process.custom_field_index_entries (company_id, entity_type_key, entity_id);
            CREATE INDEX IF NOT EXISTS idx_sp_cf_idx_text
                ON smart_process.custom_field_index_entries (company_id, entity_type_key, field_uid, val_text COLLATE "C")
                WHERE val_text IS NOT NULL;
            CREATE INDEX IF NOT EXISTS idx_sp_cf_idx_num
                ON smart_process.custom_field_index_entries (company_id, entity_type_key, field_uid, val_num)
                WHERE val_num IS NOT NULL;
            CREATE INDEX IF NOT EXISTS idx_sp_cf_idx_decimal
                ON smart_process.custom_field_index_entries (company_id, entity_type_key, field_uid, val_decimal)
                WHERE val_decimal IS NOT NULL;
            CREATE INDEX IF NOT EXISTS idx_sp_cf_idx_ts
                ON smart_process.custom_field_index_entries (company_id, entity_type_key, field_uid, val_ts)
                WHERE val_ts IS NOT NULL;
            CREATE INDEX IF NOT EXISTS idx_sp_cf_idx_uuid
                ON smart_process.custom_field_index_entries (company_id, entity_type_key, field_uid, val_uuid)
                WHERE val_uuid IS NOT NULL;
            CREATE INDEX IF NOT EXISTS idx_sp_cf_idx_bool
                ON smart_process.custom_field_index_entries (company_id, entity_type_key, field_uid, val_bool)
                WHERE val_bool IS NOT NULL;
            CREATE INDEX IF NOT EXISTS idx_sp_cf_idx_range
                ON smart_process.custom_field_index_entries USING gist (
                    company_id ext.gist_uuid_ops,
                    entity_type_key ext.gist_text_ops,
                    field_uid ext.gist_text_ops,
                    val_range
                )
                WHERE val_range IS NOT NULL;

            -- 9. smart_process.custom_field_unique_values (SHA-256 norm_hash uniqueness without runtime UNIQUE INDEX)
            CREATE TABLE IF NOT EXISTS smart_process.custom_field_unique_values (
                company_id      uuid  NOT NULL,
                entity_type_key text  COLLATE "C" NOT NULL
                    CHECK (entity_type_key ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                field_uid       text  COLLATE "C" NOT NULL
                    CHECK (field_uid ~ '^f_[0-9a-z]{8,32}$'),
                norm_hash       bytea NOT NULL CHECK (pg_catalog.octet_length(norm_hash) = 32),
                entity_id       uuid  NOT NULL,
                PRIMARY KEY (company_id, entity_type_key, field_uid, norm_hash)
            );
            CREATE INDEX IF NOT EXISTS idx_sp_cf_unique_entity
                ON smart_process.custom_field_unique_values (company_id, entity_type_key, entity_id);

            -- 10. smart_process.custom_field_entity_refs (polymorphic reverse lookup index)
            CREATE TABLE IF NOT EXISTS smart_process.custom_field_entity_refs (
                id                 uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id         uuid NOT NULL,
                source_entity_type text COLLATE "C" NOT NULL
                    CHECK (source_entity_type ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                source_entity_id   uuid NOT NULL,
                field_uid          text COLLATE "C" NOT NULL
                    CHECK (field_uid ~ '^f_[0-9a-z]{8,32}$'),
                target_entity_type text COLLATE "C" NOT NULL
                    CHECK (target_entity_type ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                target_entity_id   uuid NOT NULL,
                CONSTRAINT uq_sp_cf_entity_refs UNIQUE (
                    company_id, source_entity_type, source_entity_id, field_uid, target_entity_type, target_entity_id
                )
            );
            CREATE INDEX IF NOT EXISTS idx_sp_cf_entity_refs_target
                ON smart_process.custom_field_entity_refs (company_id, target_entity_type, target_entity_id, field_uid);
            CREATE INDEX IF NOT EXISTS idx_sp_cf_entity_refs_source
                ON smart_process.custom_field_entity_refs (company_id, source_entity_type, source_entity_id);

            -- 11. smart_process.card_layouts (deterministic role/pipeline profile with UNIQUE NULLS NOT DISTINCT)
            CREATE TABLE IF NOT EXISTS smart_process.card_layouts (
                id                    uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id            uuid        NOT NULL,
                entity_type           text        COLLATE "C" NOT NULL
                    CHECK (entity_type ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                pipeline_id           uuid        NULL,
                active_role_id        uuid        NULL,
                tabs_schema           jsonb       COMPRESSION lz4 NOT NULL DEFAULT '[]'::jsonb
                    CHECK (pg_catalog.jsonb_typeof(tabs_schema) = 'array'),
                kanban_preview_fields jsonb       NOT NULL DEFAULT '[]'::jsonb
                    CHECK (pg_catalog.jsonb_typeof(kanban_preview_fields) = 'array'),
                quick_create_fields   jsonb       NOT NULL DEFAULT '[]'::jsonb
                    CHECK (pg_catalog.jsonb_typeof(quick_create_fields) = 'array'),
                guest_safe_fields     jsonb       NOT NULL DEFAULT '[]'::jsonb
                    CHECK (pg_catalog.jsonb_typeof(guest_safe_fields) = 'array'),
                updated_at            timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CONSTRAINT uq_sp_card_layouts_profile UNIQUE NULLS NOT DISTINCT (company_id, entity_type, pipeline_id, active_role_id)
            );
            CREATE INDEX IF NOT EXISTS idx_sp_card_layouts_entity
                ON smart_process.card_layouts (company_id, entity_type);

            -- 12. smart_process.blueprints (TaskTemplateBlueprint / ProjectTemplateBlueprint)
            CREATE TABLE IF NOT EXISTS smart_process.blueprints (
                id             uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id     uuid        NOT NULL,
                blueprint_kind text        NOT NULL CHECK (blueprint_kind IN ('task_template', 'project_template')),
                title          text        NOT NULL CHECK (pg_catalog.length(pg_catalog.btrim(title)) BETWEEN 1 AND 120),
                spec           jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb
                    CHECK (pg_catalog.jsonb_typeof(spec) = 'object'),
                created_at     timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at     timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE INDEX IF NOT EXISTS idx_sp_blueprints_company_kind
                ON smart_process.blueprints (company_id, blueprint_kind);
            SQL);

        $accountBound = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id');
        $activeCompany = RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.active_company_id', 'flexcrm.company_id');
        $visibleCompanies = <<<'SQL'
            (SELECT COALESCE(
                CASE
                    WHEN pg_catalog.left(pg_catalog.btrim(pg_catalog.current_setting('flexcrm.visible_company_ids', true)), 1) = '{'
                        THEN NULLIF(pg_catalog.btrim(pg_catalog.current_setting('flexcrm.visible_company_ids', true)), '')::uuid[]
                    ELSE pg_catalog.string_to_array(NULLIF(pg_catalog.btrim(pg_catalog.current_setting('flexcrm.visible_company_ids', true)), ''), ',')::uuid[]
                END,
                ARRAY[]::uuid[]
            ))
            SQL;

        $companyRead = sprintf(
            '(%s IS NOT NULL AND ("company_id" = %s OR "company_id" = ANY(%s::uuid[])))',
            $accountBound,
            $activeCompany,
            $visibleCompanies,
        );
        $companyWrite = sprintf('(%s IS NOT NULL AND "company_id" = %s)', $accountBound, $activeCompany);

        foreach (self::TABLES as $table) {
            $rls->forTable($table)
                ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
                ->withMaintenanceRole('crm_core_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->withCustomPredicates(
                    select: $companyRead,
                    insert: $companyWrite,
                    updateUsing: $companyWrite,
                    updateCheck: $companyWrite,
                    delete: $companyWrite,
                )
                ->applyToTable();
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS smart_process.blueprints;
            DROP TABLE IF EXISTS smart_process.card_layouts;
            DROP TABLE IF EXISTS smart_process.custom_field_entity_refs;
            DROP TABLE IF EXISTS smart_process.custom_field_unique_values;
            DROP TABLE IF EXISTS smart_process.custom_field_index_entries;
            DROP TABLE IF EXISTS smart_process.custom_field_fls_policies;
            DROP TABLE IF EXISTS smart_process.custom_field_options;
            DROP TABLE IF EXISTS smart_process.custom_field_definitions;
            DROP TABLE IF EXISTS smart_process.records;
            DROP TABLE IF EXISTS smart_process.stages;
            DROP TABLE IF EXISTS smart_process.pipelines;
            DROP TABLE IF EXISTS smart_process.process_types;

            DO $$
            BEGIN
                IF pg_catalog.to_regclass('smart_process.legacy_proc_records') IS NOT NULL
                   AND pg_catalog.to_regclass('smart_process.records') IS NULL
                THEN
                    ALTER TABLE smart_process.legacy_proc_records RENAME TO records;
                END IF;
            END $$;
            SQL);
    }
};
