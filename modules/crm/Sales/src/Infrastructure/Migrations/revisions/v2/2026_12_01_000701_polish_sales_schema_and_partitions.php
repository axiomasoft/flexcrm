<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'contract';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'sales';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS sales AUTHORIZATION crm_core_owner;

            ALTER TABLE IF EXISTS sales.deals DROP COLUMN IF EXISTS kanban_rank;
            ALTER TABLE IF EXISTS sales.leads DROP COLUMN IF EXISTS kanban_rank;
            ALTER TABLE IF EXISTS sales.requests DROP COLUMN IF EXISTS kanban_rank;

            DO $$
            BEGIN
                IF pg_catalog.to_regclass('sales.pipelines') IS NOT NULL THEN
                    ALTER TABLE sales.pipelines
                        ADD COLUMN IF NOT EXISTS lead_mode text NOT NULL DEFAULT 'optional';
                    ALTER TABLE sales.pipelines
                        DROP CONSTRAINT IF EXISTS sales_pipelines_lead_mode_chk;
                    ALTER TABLE sales.pipelines
                        ADD CONSTRAINT sales_pipelines_lead_mode_chk
                        CHECK (lead_mode IN ('disabled', 'optional', 'mandatory'));
                END IF;

                IF pg_catalog.to_regclass('sales.stages') IS NOT NULL THEN
                    ALTER TABLE sales.stages DROP CONSTRAINT IF EXISTS sales_stages_semantics_chk;
                    ALTER TABLE sales.stages
                        ADD CONSTRAINT sales_stages_semantics_chk
                        CHECK (semantics IN ('open', 'closing_approval_pending', 'won', 'lost'));
                END IF;

                IF pg_catalog.to_regclass('sales.companies') IS NOT NULL THEN
                    ALTER TABLE sales.companies
                        ADD COLUMN IF NOT EXISTS ogrn text NULL;
                END IF;

                IF pg_catalog.to_regclass('sales.deals') IS NOT NULL THEN
                    ALTER TABLE sales.deals
                        ADD COLUMN IF NOT EXISTS source_lead_id uuid NULL,
                        ADD COLUMN IF NOT EXISTS lost_reason_code text NULL,
                        ADD COLUMN IF NOT EXISTS pending_gate_stage_id uuid NULL,
                        ADD COLUMN IF NOT EXISTS closed_at timestamptz NULL;
                    ALTER TABLE sales.deals DROP CONSTRAINT IF EXISTS sales_deals_status_chk;
                    ALTER TABLE sales.deals
                        ADD CONSTRAINT sales_deals_status_chk
                        CHECK (status IN ('open', 'closing_approval_pending', 'won', 'lost'));
                END IF;
            END $$;

            CREATE TABLE IF NOT EXISTS sales.timeline_entries (
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                entity_type text COLLATE "C" NOT NULL,
                entity_id uuid NOT NULL,
                actor_id uuid NULL,
                entry_kind text NOT NULL,
                visibility_scope text NOT NULL DEFAULT 'internal_team'
                    CHECK (visibility_scope IN ('public_to_record', 'internal_team', 'finance_restricted', 'private_author')),
                dept_path ext.ltree NOT NULL DEFAULT 'root'::ext.ltree,
                payload_json jsonb COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
                occurred_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (occurred_at, id)
            ) PARTITION BY RANGE (occurred_at);

            CREATE INDEX IF NOT EXISTS idx_sales_timeline_entries_entity
                ON sales.timeline_entries (company_id, entity_type, entity_id, occurred_at DESC);

            CREATE TABLE IF NOT EXISTS sales.counterparty_identifiers (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                entity_kind text NOT NULL CHECK (entity_kind IN ('company', 'contact')),
                entity_id uuid NOT NULL,
                normalized_type text NOT NULL CHECK (normalized_type IN ('inn', 'phone', 'email')),
                normalized_value text COLLATE "C" NOT NULL,
                is_primary boolean NOT NULL DEFAULT false,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (account_id, entity_kind, normalized_type, normalized_value)
            );

            CREATE TABLE IF NOT EXISTS sales.merge_redirects (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                entity_kind text NOT NULL CHECK (entity_kind IN ('company', 'contact')),
                source_id uuid NOT NULL,
                target_id uuid NOT NULL,
                merge_operation_id uuid NOT NULL,
                merged_by_actor_id uuid NOT NULL,
                merged_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, entity_kind, source_id),
                CHECK (source_id <> target_id)
            );

            CREATE TABLE IF NOT EXISTS sales.deal_quote_snapshots (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                deal_id uuid NOT NULL,
                commerce_quote_id uuid NOT NULL,
                quote_version integer NOT NULL DEFAULT 1 CHECK (quote_version > 0),
                total_net_minor bigint NOT NULL CHECK (total_net_minor >= 0),
                total_vat_minor bigint NOT NULL CHECK (total_vat_minor >= 0),
                total_gross_minor bigint NOT NULL CHECK (total_gross_minor = total_net_minor + total_vat_minor),
                currency char(3) NOT NULL DEFAULT 'RUB',
                snapshot_json jsonb COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
                synced_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, deal_id, commerce_quote_id)
            );

            CREATE TABLE IF NOT EXISTS sales.inbox_bindings (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                channel text NOT NULL,
                external_channel_id text NULL,
                thread_key text COLLATE "C" NOT NULL,
                conversation_id uuid NOT NULL,
                target_entity_type text NULL,
                target_entity_id uuid NULL,
                status text NOT NULL DEFAULT 'active',
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, channel, thread_key)
            );

            CREATE TABLE IF NOT EXISTS sales.marketing_consents (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                contact_id uuid NOT NULL,
                channel text NOT NULL CHECK (channel IN ('email', 'sms', 'messenger', 'voice')),
                status text NOT NULL CHECK (status IN ('granted', 'revoked')),
                legal_basis text NOT NULL,
                recorded_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, contact_id, channel)
            );

            CREATE TABLE IF NOT EXISTS sales.marketing_suppressions (
                company_id uuid NOT NULL,
                recipient_id uuid NOT NULL,
                list_id uuid NOT NULL,
                reason text NOT NULL CHECK (reason IN ('unsubscribe', 'hard_bounce', 'complaint')),
                lift_mode text NOT NULL CHECK (lift_mode = CASE reason WHEN 'unsubscribe' THEN 'resubscribe' ELSE 'manual_only' END),
                PRIMARY KEY (company_id, recipient_id, list_id)
            );

            CREATE TABLE IF NOT EXISTS sales.marketing_delivery_intents (
                company_id uuid NOT NULL,
                recipient_id uuid NOT NULL,
                list_id uuid NOT NULL,
                delivery_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                cancelled_at timestamptz NULL,
                PRIMARY KEY (company_id, delivery_id)
            );
            SQL);

        $accountExpr = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id');
        $companyExpr = RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.active_company_id', 'flexcrm.company_id');
        $visibleExpr = RlsPolicyBuilder::gucUuidArrayExpr('flexcrm.visible_company_ids');
        $ltreeExpr = RlsPolicyBuilder::gucTextExpr('flexcrm.org_scope_ltree');

        $companyScope = "{$accountExpr} IS NOT NULL AND company_id = {$companyExpr} AND company_id = ANY ({$visibleExpr})";
        $timelineReadScope = "{$accountExpr} IS NOT NULL AND company_id = ANY ({$visibleExpr}) AND ({$ltreeExpr} IS NULL OR dept_path OPERATOR(ext.<@) CAST({$ltreeExpr} AS ext.ltree) OR CAST({$ltreeExpr} AS ext.ltree) OPERATOR(ext.<@) dept_path)";
        $timelineWriteScope = "{$companyScope} AND ({$ltreeExpr} IS NULL OR dept_path OPERATOR(ext.<@) CAST({$ltreeExpr} AS ext.ltree))";

        $rls->forTable('timeline_entries')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->allowDelete(false)
            ->withCustomPredicates(
                select: $timelineReadScope,
                insert: $timelineWriteScope,
                updateUsing: $timelineWriteScope,
                updateCheck: $timelineWriteScope,
                delete: $timelineWriteScope,
            )
            ->applyToTable();

        $monthStart = new DateTimeImmutable('first day of this month 00:00:00', new DateTimeZone('UTC'));
        for ($offset = 0; $offset < 4; ++$offset) {
            $start = $monthStart->modify("+{$offset} month");
            $end = $start->modify('+1 month');
            $leaf = 'timeline_entries_y'.$start->format('Y').'m'.$start->format('m');
            $fromLit = $start->format('Y-m-d\T00:00:00\Z');
            $toLit = $end->format('Y-m-d\T00:00:00\Z');

            $db->unprepared(<<<SQL
                CREATE TABLE IF NOT EXISTS sales."{$leaf}"
                    PARTITION OF sales.timeline_entries
                    FOR VALUES FROM ('{$fromLit}') TO ('{$toLit}');
                SQL);

            $rls->forTable($leaf)
                ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
                ->withMaintenanceRole('crm_core_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->asLeafPartition()
                ->applyToTable();
        }

        $identScope = "{$accountExpr} IS NOT NULL AND account_id = {$accountExpr} AND company_id = {$companyExpr} AND company_id = ANY ({$visibleExpr})";
        $rls->forTable('counterparty_identifiers')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->allowDelete(false)
            ->withCustomPredicates(
                select: $identScope,
                insert: $identScope,
                updateUsing: $identScope,
                updateCheck: $identScope,
                delete: $identScope,
            )
            ->applyToTable();

        // SET SCHEMA in step 51 preserves the policies attached to these tables.
        foreach (['marketing_consents', 'marketing_suppressions', 'marketing_delivery_intents'] as $table) {
            foreach (['select', 'insert', 'update', 'delete', 'maint'] as $command) {
                $db->statement("DROP POLICY IF EXISTS {$table}_{$command} ON sales.{$table}");
            }
        }

        foreach ([
            'merge_redirects' => ['appendOnly' => true, 'delete' => false],
            'deal_quote_snapshots' => ['appendOnly' => false, 'delete' => false],
            'inbox_bindings' => ['appendOnly' => false, 'delete' => false],
            'marketing_consents' => ['appendOnly' => false, 'delete' => false],
            'marketing_suppressions' => ['appendOnly' => false, 'delete' => true],
            'marketing_delivery_intents' => ['appendOnly' => false, 'delete' => false],
        ] as $table => $cfg) {
            $builder = $rls->forTable($table)
                ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
                ->withMaintenanceRole('crm_core_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id');
            if ($cfg['appendOnly']) {
                $builder = $builder->appendOnlyWorm();
            } else {
                $builder = $builder->allowDelete($cfg['delete']);
            }
            $builder->withCustomPredicates(
                select: $companyScope,
                insert: $companyScope,
                updateUsing: $companyScope,
                updateCheck: $companyScope,
                delete: $companyScope,
            )->applyToTable();

            $db->unprepared("GRANT SELECT ON TABLE sales.{$table} TO flexcrm_archiver, flexcrm_replicator;");
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS
                sales.timeline_entries,
                sales.counterparty_identifiers,
                sales.merge_redirects,
                sales.deal_quote_snapshots,
                sales.inbox_bindings,
                sales.marketing_delivery_intents,
                sales.marketing_suppressions,
                sales.marketing_consents;
            SQL);
    }
};
