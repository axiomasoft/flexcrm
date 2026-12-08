<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E9.2 — Offline SchemaSet `vert-construction` (`vert_construction` schema, 9 `cns_*` tables).
 * Strictly zero runtime DDL, zero cross-schema foreign keys, zero floating-point columns.
 */
return new class extends FlexTenantMigration
{
    // PG19 signatures cover columns, types, defaults, collations, nullability and constraints.
    // These are the three relations from the object pack after its validation-intent migration.
    private const array OBJECT_LAYOUT = [
        'cns_estimates' => '24b9afa82c70305d95f3a1da9be3ed4a83c682f8ed6037352d16bd9407ba5e15',
        'cns_estimate_items' => 'ce81410a2fad29aa47dd752c5549f452502be6393c5f43388d53ad724ad42b92',
        'cns_work_orders' => 'dd3c2c9e7534c0ac109db8a2a031f48dac628979205a4fbc5183a25e1aa99c2e',
    ];

    private const array OBJECT_NAMES = [
        'cns_estimates' => 'cns_object_estimates',
        'cns_estimate_items' => 'cns_object_estimate_items',
        'cns_work_orders' => 'cns_object_work_orders',
    ];

    private const array OBJECT_COMPANIONS = [
        'cns_objects', 'cns_wbs_nodes', 'cns_intercompany_contracts', 'cns_subcontractor_access',
        'cns_estimate_sections', 'cns_estimate_resources', 'cns_estimate_coefficients', 'cns_change_orders',
        'cns_requests', 'cns_request_items', 'cns_works', 'cns_ks_acts', 'cns_ks_act_lines', 'cns_external_submissions',
    ];

    private const array SITE_LAYOUT = [
        'cns_sites' => '7ea3648034fee774817294e61ac752676d1f096025c49e502ba795c7bb112978',
        'cns_estimates' => '520691f72aac032023e13c565f5cce8c241d41b78a3e6e75fac850bc1fb9d700',
        'cns_estimate_items' => 'ff185f08efc17cdbdd4076332ed6ce3041b3e6a30f389c502ed4a7525994249c',
        'cns_work_orders' => 'ee0cf509e69e8ed3aedd92fedc2b5a0c27f90aa925a00a1e0ef0e7b1c021e7b7',
        'cns_work_order_progress' => 'b3689e985eb4e01f946428d23ce06b3308820458ada9bd20fe761a4e74a5bbf7',
        'cns_ks2_acts' => 'd9a8771d760873405cfac6b282699e93096f8a2c7e5217fd00bd119b66e04ce7',
        'cns_ks2_lines' => 'e0329c5099e031135e616625f18fde302efe69516071dd2d2dbed538b419b670',
        'cns_ks3_certificates' => '67bd62ae72367ff1efffeba595b0be11355090545e8f45959a7c839bd9c26865',
        'cns_site_contractors' => 'ff02b7ded7de3b0efd42aa3e40d189e168f035f80afe9a085521b6bfe6adbb3a',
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
        return 'vert_construction';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->statement('SET LOCAL search_path = pg_catalog, ext, pg_temp');
        $layout = $this->layout($db);
        if ($layout === 'both') {
            $this->bindObjectGuards($db, true);
            return;
        }
        if ($layout === 'site') {
            return;
        }
        if ($layout === 'object') {
            $this->renameObjectTables($db, true);
        }

        $db->unprepared(<<<'SQL'
            CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA ext;
            CREATE EXTENSION IF NOT EXISTS ltree WITH SCHEMA ext;
            CREATE SCHEMA IF NOT EXISTS vert_construction AUTHORIZATION crm_core_owner;

            -- 1. Construction sites and WBS hierarchy (ltree)
            CREATE TABLE vert_construction.cns_sites (
                id                      uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id              uuid NOT NULL,
                company_id              uuid NOT NULL,
                parent_site_id          uuid REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
                wbs_path                ltree NOT NULL,
                code                    text COLLATE "C" NOT NULL,
                name                    text NOT NULL,
                site_kind               text COLLATE "C" NOT NULL
                    CHECK (site_kind IN ('project_site', 'building', 'section', 'floor', 'zone')),
                status                  text COLLATE "C" NOT NULL DEFAULT 'planning'
                    CHECK (status IN ('planning', 'active', 'suspended', 'commissioning', 'completed', 'archived')),
                address_text            text,
                cadastral_number        text COLLATE "C",
                customer_company_id     uuid,
                deal_id                 uuid,
                project_space_id        uuid,
                contract_budget_minor   bigint NOT NULL DEFAULT 0 CHECK (contract_budget_minor >= 0),
                internal_cost_cap_minor bigint NOT NULL DEFAULT 0 CHECK (internal_cost_cap_minor >= 0),
                currency                char(3) NOT NULL DEFAULT 'RUB',
                planned_start_date      date,
                planned_end_date        date,
                owner_user_id           uuid NOT NULL,
                department_id           uuid,
                dept_path               ltree,
                created_at              timestamptz NOT NULL DEFAULT now(),
                updated_at              timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, company_id, code),
                CONSTRAINT chk_cns_sites_dates CHECK (
                    planned_end_date IS NULL
                    OR planned_start_date IS NULL
                    OR planned_end_date >= planned_start_date
                )
            );

            CREATE INDEX idx_cns_sites_wbs_gist
                ON vert_construction.cns_sites USING GIST (company_id, wbs_path gist_ltree_ops(siglen=128));
            CREATE INDEX idx_cns_sites_company_status
                ON vert_construction.cns_sites (account_id, company_id, status);

            -- 2. Construction estimates (Minstroy Order 421/pr: BIM / RIM / commercial)
            CREATE TABLE vert_construction.cns_estimates (
                id                           uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id                   uuid NOT NULL,
                company_id                   uuid NOT NULL,
                site_id                      uuid NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
                estimate_number              text COLLATE "C" NOT NULL,
                revision_no                  integer NOT NULL DEFAULT 1 CHECK (revision_no >= 1),
                title                        text NOT NULL,
                methodology                  text COLLATE "C" NOT NULL
                    CHECK (methodology IN ('rim_421pr', 'bim_421pr', 'commercial')),
                price_level_quarter          text COLLATE "C" NOT NULL,
                status                       text COLLATE "C" NOT NULL DEFAULT 'draft'
                    CHECK (status IN ('draft', 'validating', 'validation_failed', 'approved', 'superseded', 'archived')),
                validation_421pr_status      text COLLATE "C" NOT NULL DEFAULT 'pending'
                    CHECK (validation_421pr_status IN ('pending', 'passed', 'passed_with_warnings', 'failed')),
                validation_report_json       jsonb NOT NULL DEFAULT '{}'::jsonb,
                validated_at                 timestamptz,
                source_file_id               uuid,
                total_direct_cost_minor      bigint NOT NULL DEFAULT 0 CHECK (total_direct_cost_minor >= 0),
                total_overhead_minor         bigint NOT NULL DEFAULT 0 CHECK (total_overhead_minor >= 0),
                total_estimated_profit_minor bigint NOT NULL DEFAULT 0 CHECK (total_estimated_profit_minor >= 0),
                total_net_minor              bigint NOT NULL DEFAULT 0 CHECK (total_net_minor >= 0),
                vat_rate_code                text COLLATE "C" NOT NULL DEFAULT 'vat_22',
                total_vat_minor              bigint NOT NULL DEFAULT 0 CHECK (total_vat_minor >= 0),
                total_gross_minor            bigint NOT NULL DEFAULT 0 CHECK (total_gross_minor = total_net_minor + total_vat_minor),
                internal_margin_minor        bigint NOT NULL DEFAULT 0,
                currency                     char(3) NOT NULL DEFAULT 'RUB',
                created_by                   uuid NOT NULL,
                approved_by                  uuid,
                approved_at                  timestamptz,
                created_at                   timestamptz NOT NULL DEFAULT now(),
                updated_at                   timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, company_id, site_id, estimate_number, revision_no)
            );

            CREATE INDEX idx_cns_estimates_site
                ON vert_construction.cns_estimates (account_id, company_id, site_id, status);

            -- 3. Estimate items (GESN/FER/materials/machinery)
            CREATE TABLE vert_construction.cns_estimate_items (
                id                       uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id               uuid NOT NULL,
                company_id               uuid NOT NULL,
                estimate_id              uuid NOT NULL REFERENCES vert_construction.cns_estimates(id) ON DELETE CASCADE,
                section_code             text COLLATE "C" NOT NULL,
                line_no                  integer NOT NULL CHECK (line_no >= 1),
                normative_code           text COLLATE "C" NOT NULL,
                item_kind                text COLLATE "C" NOT NULL
                    CHECK (item_kind IN ('work', 'material', 'machinery', 'equipment', 'transport')),
                name                     text NOT NULL,
                okei_unit_code           text COLLATE "C" NOT NULL,
                unit_label               text NOT NULL,
                quantity                 numeric(18,6) NOT NULL CHECK (quantity > 0),
                unit_price_net_minor     bigint NOT NULL CHECK (unit_price_net_minor >= 0),
                overhead_bps             integer NOT NULL DEFAULT 0 CHECK (overhead_bps BETWEEN 0 AND 100000),
                profit_bps               integer NOT NULL DEFAULT 0 CHECK (profit_bps BETWEEN 0 AND 100000),
                line_net_minor           bigint NOT NULL CHECK (line_net_minor >= 0),
                internal_unit_cost_minor bigint NOT NULL DEFAULT 0 CHECK (internal_unit_cost_minor >= 0),
                closed_quantity_cumul    numeric(18,6) NOT NULL DEFAULT 0 CHECK (closed_quantity_cumul >= 0),
                UNIQUE (estimate_id, line_no),
                CONSTRAINT chk_cns_estimate_item_not_overclosed CHECK (closed_quantity_cumul <= quantity)
            );

            CREATE INDEX idx_cns_estimate_items_estimate
                ON vert_construction.cns_estimate_items (account_id, company_id, estimate_id);

            -- 4. Work orders (internal crews and external subcontractors)
            CREATE TABLE vert_construction.cns_work_orders (
                id                    uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id            uuid NOT NULL,
                company_id            uuid NOT NULL,
                site_id               uuid NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
                estimate_id           uuid NOT NULL REFERENCES vert_construction.cns_estimates(id) ON DELETE RESTRICT,
                order_number          text COLLATE "C" NOT NULL,
                title                 text NOT NULL,
                status                text COLLATE "C" NOT NULL DEFAULT 'issued'
                    CHECK (status IN ('draft', 'issued', 'in_progress', 'submitted_for_acceptance', 'accepted', 'rejected', 'closed')),
                contractor_company_id uuid,
                assignee_user_id      uuid NOT NULL,
                supervisor_user_id    uuid NOT NULL,
                planned_start_date    date NOT NULL,
                planned_end_date      date NOT NULL,
                planned_amount_minor  bigint NOT NULL DEFAULT 0 CHECK (planned_amount_minor >= 0),
                created_at            timestamptz NOT NULL DEFAULT now(),
                updated_at            timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, company_id, order_number),
                CONSTRAINT chk_cns_wo_dates CHECK (planned_end_date >= planned_start_date)
            );

            CREATE INDEX idx_cns_work_orders_site_status
                ON vert_construction.cns_work_orders (account_id, company_id, site_id, status);

            -- 5. Work order progress log (KS-6a / photo evidence)
            CREATE TABLE vert_construction.cns_work_order_progress (
                id                 uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id         uuid NOT NULL,
                company_id         uuid NOT NULL,
                site_id            uuid NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
                work_order_id      uuid NOT NULL REFERENCES vert_construction.cns_work_orders(id) ON DELETE RESTRICT,
                estimate_item_id   uuid NOT NULL REFERENCES vert_construction.cns_estimate_items(id) ON DELETE RESTRICT,
                reported_date      date NOT NULL,
                reported_quantity  numeric(18,6) NOT NULL CHECK (reported_quantity > 0),
                accepted_quantity  numeric(18,6) CHECK (accepted_quantity IS NULL OR (accepted_quantity >= 0 AND accepted_quantity <= reported_quantity)),
                acceptance_status  text COLLATE "C" NOT NULL DEFAULT 'submitted'
                    CHECK (acceptance_status IN ('submitted', 'accepted', 'partially_accepted', 'rejected')),
                evidence_file_ids  uuid[] NOT NULL DEFAULT ARRAY[]::uuid[],
                submitted_by       uuid NOT NULL,
                reviewed_by        uuid,
                reviewed_at        timestamptz,
                review_comment     text,
                included_in_ks2_id uuid,
                created_at         timestamptz NOT NULL DEFAULT now()
            );

            CREATE INDEX idx_cns_wo_progress_order
                ON vert_construction.cns_work_order_progress (account_id, company_id, work_order_id, acceptance_status);

            -- 6. KS-2 acts (402-FZ immutable statutory hold >= 5 years)
            CREATE TABLE vert_construction.cns_ks2_acts (
                id                      uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id              uuid NOT NULL,
                company_id              uuid NOT NULL,
                site_id                 uuid NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
                estimate_id             uuid NOT NULL REFERENCES vert_construction.cns_estimates(id) ON DELETE RESTRICT,
                act_number              text COLLATE "C" NOT NULL,
                revision_no             integer NOT NULL DEFAULT 1 CHECK (revision_no >= 1),
                supersedes_ks2_id       uuid REFERENCES vert_construction.cns_ks2_acts(id) ON DELETE RESTRICT,
                accounting_direction    text COLLATE "C" NOT NULL
                    CHECK (accounting_direction IN ('receivable_sale', 'payable_purchase')),
                counterparty_company_id uuid NOT NULL,
                period_start            date NOT NULL,
                period_end              date NOT NULL,
                act_date                date NOT NULL,
                status                  text COLLATE "C" NOT NULL DEFAULT 'draft'
                    CHECK (status IN ('draft', 'in_approval', 'signed_internal', 'edo_dispatched', 'accepted_final', 'superseded', 'voided')),
                total_net_minor         bigint NOT NULL DEFAULT 0 CHECK (total_net_minor >= 0),
                vat_rate_code           text COLLATE "C" NOT NULL DEFAULT 'vat_22',
                total_vat_minor         bigint NOT NULL DEFAULT 0 CHECK (total_vat_minor >= 0),
                total_gross_minor       bigint NOT NULL DEFAULT 0 CHECK (total_gross_minor = total_net_minor + total_vat_minor),
                currency                char(3) NOT NULL DEFAULT 'RUB',
                edo_format_code         text COLLATE "C" NOT NULL DEFAULT 'fns_691_ks2',
                edo_package_id          text COLLATE "C",
                signed_xml_file_id      uuid,
                pdf_file_id             uuid,
                document_jcs_sha256     char(64),
                finance_operation_id    uuid,
                statutory_hold_until    timestamptz,
                created_by              uuid NOT NULL,
                finalized_by            uuid,
                finalized_at            timestamptz,
                created_at              timestamptz NOT NULL DEFAULT now(),
                updated_at              timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, company_id, act_number, revision_no),
                CONSTRAINT chk_cns_ks2_period CHECK (period_end >= period_start)
            );

            CREATE INDEX idx_cns_ks2_site_status
                ON vert_construction.cns_ks2_acts (account_id, company_id, site_id, status);

            -- 7. KS-2 lines
            CREATE TABLE vert_construction.cns_ks2_lines (
                id                   uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id           uuid NOT NULL,
                company_id           uuid NOT NULL,
                ks2_act_id           uuid NOT NULL REFERENCES vert_construction.cns_ks2_acts(id) ON DELETE CASCADE,
                estimate_item_id     uuid NOT NULL REFERENCES vert_construction.cns_estimate_items(id) ON DELETE RESTRICT,
                line_no              integer NOT NULL CHECK (line_no >= 1),
                normative_code       text COLLATE "C" NOT NULL,
                work_name            text NOT NULL,
                okei_unit_code       text COLLATE "C" NOT NULL,
                quantity             numeric(18,6) NOT NULL CHECK (quantity > 0),
                unit_price_net_minor bigint NOT NULL CHECK (unit_price_net_minor >= 0),
                line_net_minor       bigint NOT NULL CHECK (line_net_minor >= 0),
                line_vat_minor       bigint NOT NULL CHECK (line_vat_minor >= 0),
                line_gross_minor     bigint NOT NULL CHECK (line_gross_minor = line_net_minor + line_vat_minor),
                UNIQUE (ks2_act_id, line_no)
            );

            -- 8. KS-3 certificates (cumulative cost breakdown)
            CREATE TABLE vert_construction.cns_ks3_certificates (
                id                           uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id                   uuid NOT NULL,
                company_id                   uuid NOT NULL,
                site_id                      uuid NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
                certificate_number           text COLLATE "C" NOT NULL,
                accounting_direction         text COLLATE "C" NOT NULL
                    CHECK (accounting_direction IN ('receivable_sale', 'payable_purchase')),
                counterparty_company_id      uuid NOT NULL,
                period_start                 date NOT NULL,
                period_end                   date NOT NULL,
                certificate_date             date NOT NULL,
                status                       text COLLATE "C" NOT NULL DEFAULT 'draft'
                    CHECK (status IN ('draft', 'in_approval', 'accepted_final', 'voided')),
                included_ks2_ids             uuid[] NOT NULL CHECK (cardinality(included_ks2_ids) >= 1),
                cumulative_since_start_minor bigint NOT NULL CHECK (cumulative_since_start_minor >= 0),
                cumulative_ytd_minor         bigint NOT NULL CHECK (cumulative_ytd_minor >= 0),
                period_net_minor             bigint NOT NULL CHECK (period_net_minor >= 0),
                period_vat_minor             bigint NOT NULL CHECK (period_vat_minor >= 0),
                period_gross_minor           bigint NOT NULL CHECK (period_gross_minor = period_net_minor + period_vat_minor),
                currency                     char(3) NOT NULL DEFAULT 'RUB',
                pdf_file_id                  uuid,
                statutory_hold_until         timestamptz,
                created_by                   uuid NOT NULL,
                created_at                   timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, company_id, certificate_number)
            );

            -- 9. External subcontractor & supervision site bindings (app:construction_external)
            CREATE TABLE vert_construction.cns_site_contractors (
                id                    uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id            uuid NOT NULL,
                company_id            uuid NOT NULL,
                site_id               uuid NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
                contractor_company_id uuid NOT NULL,
                external_user_id      uuid NOT NULL,
                contractor_role_kind  text COLLATE "C" NOT NULL
                    CHECK (contractor_role_kind IN ('subcontractor', 'technical_supervision', 'designer_supervision')),
                allowed_wbs_subtree   ltree,
                status                text COLLATE "C" NOT NULL DEFAULT 'active'
                    CHECK (status IN ('active', 'suspended', 'revoked')),
                assigned_by           uuid NOT NULL,
                assigned_at           timestamptz NOT NULL DEFAULT now(),
                revoked_at            timestamptz,
                UNIQUE (account_id, site_id, external_user_id)
            );

            CREATE INDEX idx_cns_site_contractors_user
                ON vert_construction.cns_site_contractors (account_id, external_user_id, status)
                INCLUDE (site_id, company_id, allowed_wbs_subtree);
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->statement('SET LOCAL search_path = pg_catalog, ext, pg_temp');
        $layout = $this->layout($db);
        if ($layout === 'empty' || $layout === 'object') {
            return;
        }

        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS vert_construction.cns_site_contractors;
            DROP TABLE IF EXISTS vert_construction.cns_ks3_certificates;
            DROP TABLE IF EXISTS vert_construction.cns_ks2_lines;
            DROP TABLE IF EXISTS vert_construction.cns_ks2_acts;
            DROP TABLE IF EXISTS vert_construction.cns_work_order_progress;
            DROP TABLE IF EXISTS vert_construction.cns_work_orders;
            DROP TABLE IF EXISTS vert_construction.cns_estimate_items;
            DROP TABLE IF EXISTS vert_construction.cns_estimates;
            DROP TABLE IF EXISTS vert_construction.cns_sites;
            SQL);
        if ($layout === 'both') {
            $this->renameObjectTables($db, false);
        }
    }

    /** The forward ACL migration also runs for journals containing the original site-pack checksums. */
    public function installedRelations(ConnectionInterface $db): array
    {
        $db->statement('SET LOCAL search_path = pg_catalog, ext, pg_temp');
        return match ($this->layout($db)) {
            'site' => array_keys(self::SITE_LAYOUT),
            'both' => [...array_keys(self::SITE_LAYOUT), ...self::OBJECT_COMPANIONS, ...array_values(self::OBJECT_NAMES)],
            default => throw new LogicException('Construction site tables are missing from the recorded installation.'),
        };
    }

    private function layout(ConnectionInterface $db): string
    {
        $names = [...array_keys(self::SITE_LAYOUT), ...array_values(self::OBJECT_NAMES), ...self::OBJECT_COMPANIONS];
        $catalog = <<<'SQL'
            SELECT c.relname, c.relkind, c.relowner = 'crm_core_owner'::regrole AS owned,
                encode(sha256(convert_to(concat_ws(E'\n',
                    (SELECT string_agg(concat_ws('|', a.attname,
                                CASE WHEN t.typname = 'ltree' AND t.typnamespace = (SELECT extnamespace FROM pg_extension WHERE extname = 'ltree')
                                     THEN 'ltree' ELSE format_type(a.atttypid, a.atttypmod) END,
                                a.attnotnull, a.attidentity, a.attgenerated,
                                a.attcollation::regcollation::text, pg_get_expr(d.adbin, d.adrelid)), E'\n' ORDER BY a.attnum)
                        FROM pg_attribute a JOIN pg_type t ON t.oid = a.atttypid
                        LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
                        WHERE a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped),
                    (SELECT string_agg(pg_get_constraintdef(k.oid), E'\n' ORDER BY pg_get_constraintdef(k.oid) COLLATE "C")
                        FROM pg_constraint k WHERE k.conrelid = c.oid AND k.contype <> 'n')
                ), 'UTF8')), 'hex') AS signature
            FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'vert_construction'
            SQL;
        // All relation names are fixed in this migration. Keeping this catalog query self-contained
        // also lets the offline SchemaSet preview prepare its empty-database DDL without a PDO.
        $rows = $db->select($catalog." AND c.relname = ANY('{".implode(',', $names)."}'::text[])", [], false);
        $relations = [];
        foreach ($rows as $row) {
            if ($row->relkind !== 'r' || ! $row->owned) {
                throw new LogicException('Unexpected Construction relation type or owner for '.$row->relname);
            }
            $relations[$row->relname] = $row->signature;
        }

        $site = array_intersect_key($relations, self::SITE_LAYOUT);
        $destinations = [];
        foreach (self::OBJECT_NAMES as $old => $new) {
            $destinations[$new] = self::OBJECT_LAYOUT[$old];
        }
        $moved = array_intersect_key($relations, $destinations);
        $companions = count(array_intersect(self::OBJECT_COMPANIONS, array_keys($relations)));

        return match (true) {
            $relations === [] => 'empty',
            $companions === 0 && $moved === [] && $site == self::SITE_LAYOUT => 'site',
            $companions === count(self::OBJECT_COMPANIONS) && $moved === [] && $site == self::OBJECT_LAYOUT => 'object',
            $companions === count(self::OBJECT_COMPANIONS) && $moved == $destinations && $site == self::SITE_LAYOUT => 'both',
            default => throw new LogicException('Unrecognized or mixed Construction object/site schema.'),
        };
    }

    private function renameObjectTables(ConnectionInterface $db, bool $forward): void
    {
        $renames = $forward ? self::OBJECT_NAMES : array_flip(self::OBJECT_NAMES);
        foreach ($renames as $from => $to) {
            $db->statement("ALTER TABLE vert_construction.{$from} RENAME TO {$to}");
        }

        $this->bindObjectGuards($db, $forward);
    }

    public function bindObjectGuards(ConnectionInterface $db, bool $forward): void
    {
        // PostgreSQL retargets FK and trigger OIDs on RENAME. PL/pgSQL resolves table names
        // from the stored source, including the TG_TABLE_NAME branch for approved change orders.
        $toObject = [
            'vert_construction.cns_estimates' => 'vert_construction.cns_object_estimates',
            'vert_construction.cns_estimate_items' => 'vert_construction.cns_object_estimate_items',
            "'cns_estimate_items'" => "'cns_object_estimate_items'",
        ];
        $toLegacy = array_flip($toObject);
        foreach ([
            'verify_ks_items_headroom(uuid,text,uuid[])' => '7b251e94249df5d919ab8a7fdf1bbf9ad1bd87a4fdd81facc226a2f0e59b0c6c',
            'trg_cns_ks_act_lines_guard_fn()' => '21ffeecf432cd0ef0d8a8f5d23c146d74e0946c94b40102facfdff898241c206',
            'trg_cns_estimate_children_guard_fn()' => '0d8c6ab5ead007819f9caacb17e6bc7d20d970649881ea23742fc7dbe0e6f9a8',
        ] as $signature => $originalHash) {
            $guard = $db->selectOne(<<<'SQL'
                SELECT p.prosrc, pg_get_functiondef(p.oid) AS definition FROM pg_proc p
                WHERE p.oid = to_regprocedure(?) AND p.proowner = 'crm_core_owner'::regrole
                    AND p.prosecdef AND p.proconfig = ARRAY['search_path=pg_catalog, pg_temp']
                    AND p.prolang = (SELECT oid FROM pg_language WHERE lanname = 'plpgsql')
                SQL, ['vert_construction.'.$signature], false);
            if ($guard === null || hash('sha256', strtr($guard->prosrc, $toLegacy)) !== $originalHash) {
                throw new LogicException('Unrecognized Construction guard '.$signature);
            }
            $definition = strtr($guard->definition, $forward ? $toObject : $toLegacy);
            if ($definition !== $guard->definition) {
                $db->unprepared($definition);
            }
        }

        // The guard functions execute as crm_core_owner under FORCE RLS. Their existing
        // company-scoped read and row-lock policies also need to apply to that definer.
        $guardRoles = $forward ? 'crm_core_migrator, crm_core_owner' : 'crm_core_migrator';
        foreach (['cns_estimates', 'cns_estimate_items', 'cns_ks_acts', 'cns_ks_act_lines', 'cns_change_orders'] as $old) {
            $physical = $forward ? (self::OBJECT_NAMES[$old] ?? $old) : $old;
            foreach (['read', 'lock'] as $command) {
                $db->statement("ALTER POLICY p_{$old}_guard_{$command} ON vert_construction.{$physical} TO {$guardRoles}");
            }
        }
    }
};
