<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E5.2 — `entities` schema of the EntityDirectory module (ADR-N11, ADR-N12, CF-06, CF-10, CF-14, CF-15).
 *
 * - `entity_type_catalog`: runtime `sp.<slug>` registry rows (0 DDL per registered type) + optional AOT mirrors.
 * - `entity_relations`: polymorphic relation graph (0 cross-schema FK; integrity is reconciled via Wire exists_batch).
 * - `search_documents`: BitmapOr search projection (`tsv_public` / `tsv_restricted` GIN + `trgm_text` GIN trigram).
 * - `idempotency_keys`: PG 19 `ON CONFLICT ... DO SELECT FOR UPDATE` replay store bound to the account scope.
 *
 * Every table receives ENABLE + FORCE RLS and exactly 4 command-specific InitPlan policies via RlsPolicyBuilder (S08).
 */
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
        return 'entities';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS entities AUTHORIZATION crm_core_owner;
            REVOKE ALL ON SCHEMA entities FROM PUBLIC;
            GRANT USAGE ON SCHEMA entities
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator, flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner IN SCHEMA entities
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            SET LOCAL ROLE crm_core_migrator;
            ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_migrator IN SCHEMA entities
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            SET LOCAL ROLE crm_core_owner;

            CREATE TABLE IF NOT EXISTS entities.entity_type_catalog (
                type_key            text        COLLATE "C" PRIMARY KEY
                    CHECK (type_key ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                source_kind         text        COLLATE "C" NOT NULL
                    CHECK (source_kind IN ('aot_core', 'aot_vertical', 'runtime_sp')),
                capability_prefix   text        COLLATE "C" NOT NULL
                    CHECK (capability_prefix ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                company_id          uuid        NULL,
                is_active           boolean     NOT NULL DEFAULT true,
                schema_version      integer     NOT NULL DEFAULT 1 CHECK (schema_version >= 1),
                owner_cell          text        COLLATE "C" NOT NULL DEFAULT 'crm'
                    CHECK (owner_cell IN ('central', 'crm', 'files', 'messenger', 'feed', 'ai')),
                owner_module        text        COLLATE "C" NOT NULL DEFAULT 'smart_processes',
                title_singular      text        NOT NULL CHECK (pg_catalog.length(title_singular) BETWEEN 1 AND 120),
                title_plural        text        NOT NULL CHECK (pg_catalog.length(title_plural) BETWEEN 1 AND 120),
                tariff_slot         text        COLLATE "C" NULL
                    CHECK (tariff_slot IS NULL OR tariff_slot ~ '^(plan|app|addon|pack):[a-z][a-z0-9_]{1,47}$'),
                requires_app_seat   boolean     NOT NULL DEFAULT false,
                capabilities_json   jsonb       NOT NULL DEFAULT '{}'::jsonb CHECK (pg_catalog.jsonb_typeof(capabilities_json) = 'object'),
                created_by_actor_id uuid        NULL,
                created_at          timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at          timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CONSTRAINT chk_entity_type_catalog_source CHECK (
                    (source_kind = 'runtime_sp' AND type_key ~ '^sp\.[a-z][a-z0-9_]{1,39}$'
                        AND company_id IS NOT NULL AND created_by_actor_id IS NOT NULL)
                    OR (source_kind IN ('aot_core', 'aot_vertical') AND type_key !~ '^sp\.' AND company_id IS NULL)
                ),
                CONSTRAINT chk_entity_type_catalog_seat_slot CHECK (NOT requires_app_seat OR tariff_slot IS NOT NULL)
            );
            CREATE INDEX IF NOT EXISTS idx_entity_type_catalog_lookup
                ON entities.entity_type_catalog (company_id, is_active, type_key);

            CREATE TABLE IF NOT EXISTS entities.entity_relations (
                id                  uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id          uuid        NOT NULL,
                source_type         text        COLLATE "C" NOT NULL
                    CHECK (source_type ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                source_id           uuid        NOT NULL,
                target_type         text        COLLATE "C" NOT NULL
                    CHECK (target_type ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                target_id           uuid        NOT NULL,
                relation_kind       text        COLLATE "C" NOT NULL DEFAULT 'related'
                    CHECK (relation_kind ~ '^[a-z][a-z0-9_]{1,63}$'),
                metadata            jsonb       NOT NULL DEFAULT '{}'::jsonb CHECK (pg_catalog.jsonb_typeof(metadata) = 'object'),
                relation_state      text        COLLATE "C" NOT NULL DEFAULT 'active'
                    CHECK (relation_state IN ('active', 'archived')),
                created_by_actor_id uuid        NOT NULL,
                created_at          timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT chk_entity_relations_no_self_loop CHECK (NOT (source_type = target_type AND source_id = target_id)),
                CONSTRAINT uq_entity_relations_edge UNIQUE (company_id, source_type, source_id, target_type, target_id, relation_kind)
            );
            CREATE INDEX IF NOT EXISTS idx_entity_relations_source
                ON entities.entity_relations (company_id, source_type, source_id);
            CREATE INDEX IF NOT EXISTS idx_entity_relations_target
                ON entities.entity_relations (company_id, target_type, target_id);

            CREATE TABLE IF NOT EXISTS entities.search_documents (
                entity_type      text        COLLATE "C" NOT NULL
                    CHECK (entity_type ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                entity_id        uuid        NOT NULL,
                company_id       uuid        NOT NULL,
                title            text        NOT NULL,
                tsv_public       tsvector    NOT NULL,
                tsv_restricted   tsvector    NOT NULL,
                trgm_text        text        NOT NULL,
                acl_guard        jsonb       NOT NULL DEFAULT '{}'::jsonb CHECK (pg_catalog.jsonb_typeof(acl_guard) = 'object'),
                owner_actor_id   uuid        NULL,
                fls_contour_keys text[]      NOT NULL DEFAULT '{}',
                updated_at       timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (entity_type, entity_id)
            );
            CREATE INDEX IF NOT EXISTS idx_search_documents_tsv_public
                ON entities.search_documents USING gin (tsv_public);
            CREATE INDEX IF NOT EXISTS idx_search_documents_tsv_restricted
                ON entities.search_documents USING gin (tsv_restricted);
            CREATE INDEX IF NOT EXISTS idx_search_documents_trgm
                ON entities.search_documents USING gin (trgm_text ext.gin_trgm_ops);
            CREATE INDEX IF NOT EXISTS idx_search_documents_company
                ON entities.search_documents (company_id, entity_type, updated_at DESC);

            CREATE TABLE IF NOT EXISTS entities.idempotency_keys (
                account_scope    uuid        NOT NULL,
                idempotency_key  text        COLLATE "C" NOT NULL CHECK (idempotency_key ~ '^[A-Za-z0-9._:-]{1,255}$'),
                request_jcs_hash bytea       NOT NULL CHECK (pg_catalog.octet_length(request_jcs_hash) = 32),
                response_payload jsonb       NULL,
                status_code      integer     NULL CHECK (status_code IS NULL OR status_code BETWEEN 200 AND 599),
                expires_at       timestamptz NOT NULL,
                created_at       timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (account_scope, idempotency_key)
            );
            CREATE INDEX IF NOT EXISTS idx_entities_idempotency_expiry
                ON entities.idempotency_keys (expires_at);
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
        $catalogRead = sprintf(
            '(%s IS NOT NULL AND ("company_id" IS NULL OR "company_id" = %s OR "company_id" = ANY(%s::uuid[])))',
            $accountBound,
            $activeCompany,
            $visibleCompanies,
        );
        $accountScope = sprintf('("account_scope" = %s)', $accountBound);

        // 1. Runtime type catalog: retire-only (no runtime DELETE, spec S03 matrix row `entities.entity_type_catalog`).
        $rls->forTable('entity_type_catalog')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $catalogRead,
                insert: $companyWrite,
                updateUsing: $companyWrite,
                updateCheck: $companyWrite,
                delete: $companyWrite,
            )
            ->allowDelete(false)
            ->applyToTable();

        // 2. Relation graph: company-scoped read (active or visible holding companies), active-company writes.
        $rls->forTable('entity_relations')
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

        // 3. Search projection: identical company contour; ACL post-filtering happens through EntityAuthority.
        $rls->forTable('search_documents')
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

        // 4. Idempotency receipts: strictly bound to the signed account scope.
        $rls->forTable('idempotency_keys')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $accountScope,
                insert: $accountScope,
                updateUsing: $accountScope,
                updateCheck: $accountScope,
                delete: $accountScope,
            )
            ->applyToTable();
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS entities.idempotency_keys;
            DROP TABLE IF EXISTS entities.search_documents;
            DROP TABLE IF EXISTS entities.entity_relations;
            DROP TABLE IF EXISTS entities.entity_type_catalog;
            DROP SCHEMA IF EXISTS entities;
            SQL);
    }
};
