<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * Golden reference domain table migration (`sales.deals` in dedicated `sales` schema).
 */
return new class extends FlexTenantMigration {
    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'sales';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->statement('CREATE SCHEMA IF NOT EXISTS sales AUTHORIZATION crm_core_owner');
        $db->statement('GRANT USAGE ON SCHEMA sales TO crm_core_runtime, crm_core_worker, crm_core_maintenance');

        $db->statement(<<<'SQL'
            CREATE TABLE sales.deals (
                id                 uuid PRIMARY KEY DEFAULT uuidv7(),
                company_id         uuid NOT NULL,
                pipeline_id        uuid NOT NULL,
                stage_id           uuid NOT NULL,
                title              varchar(255) NOT NULL,
                counterparty_id    uuid NULL,
                primary_contact_id uuid NULL,
                responsible_id     uuid NOT NULL,
                amount_minor       bigint NOT NULL DEFAULT 0,
                currency_code      char(3) NOT NULL DEFAULT 'RUB',
                amount_mode        varchar(24) NOT NULL DEFAULT 'manual'
                    CONSTRAINT ck_sales_deals_amount_mode CHECK (amount_mode IN ('manual', 'items', 'synced_quote')),
                lifecycle_state    varchar(24) NOT NULL DEFAULT 'open'
                    CONSTRAINT ck_sales_deals_state CHECK (lifecycle_state IN ('open', 'closing_approval_pending', 'won', 'lost', 'archived')),
                lost_reason_code   varchar(64) NULL,
                custom_fields      jsonb NOT NULL DEFAULT '{}'::jsonb,
                version            integer NOT NULL DEFAULT 1 CHECK (version >= 1),
                acl_version        bigint NOT NULL DEFAULT 1 CHECK (acl_version >= 1),
                created_by         uuid NOT NULL,
                created_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
                closed_at          timestamptz NULL
            )
            SQL);

        $db->statement('CREATE INDEX idx_sales_deals_company_pipeline_stage ON sales.deals (company_id, pipeline_id, stage_id) WHERE lifecycle_state = \'open\'');
        $db->statement('CREATE INDEX idx_sales_deals_responsible ON sales.deals (company_id, responsible_id)');

        $rls->enforceScopedRls(
            table: 'deals',
            scopeColumn: 'company_id',
            activeScopeGuc: 'flexcrm.active_company_id',
            visibleScopesFunctionCall: 'org.resolve_visible_companies_v1()',
            maintenanceRole: 'crm_core_maintenance',
            runtimeRoles: ['crm_core_runtime', 'crm_core_worker'],
        );
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->statement('DROP TABLE IF EXISTS sales.deals');
    }
};
