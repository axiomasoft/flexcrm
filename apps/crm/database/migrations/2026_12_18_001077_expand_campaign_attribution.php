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
        return 'expand';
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
            CREATE TABLE sales.campaign_click_receipts (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                campaign_recipient_id uuid NOT NULL,
                simulator_event_id uuid NOT NULL,
                occurred_at timestamptz NOT NULL CHECK (isfinite(occurred_at)),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, simulator_event_id),
                UNIQUE (company_id, campaign_recipient_id, id),
                FOREIGN KEY (company_id, campaign_recipient_id)
                    REFERENCES sales.campaign_recipients(company_id, id)
            );
            CREATE INDEX campaign_click_receipts_recipient_idx
                ON sales.campaign_click_receipts (company_id, campaign_recipient_id, occurred_at DESC, id DESC);

            ALTER TABLE sales.requests
                ADD COLUMN IF NOT EXISTS campaign_recipient_id uuid,
                ADD COLUMN IF NOT EXISTS campaign_click_receipt_id uuid,
                ADD COLUMN IF NOT EXISTS campaign_attributed_at timestamptz,
                ADD CONSTRAINT requests_campaign_pair
                    CHECK (num_nonnulls(campaign_recipient_id, campaign_click_receipt_id, campaign_attributed_at) IN (0, 3)) NOT VALID,
                ADD CONSTRAINT requests_campaign_recipient_fk
                    FOREIGN KEY (company_id, campaign_recipient_id, campaign_click_receipt_id)
                    REFERENCES sales.campaign_click_receipts(company_id, campaign_recipient_id, id) NOT VALID;
            SQL);

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            SQL;

        $rls->forTable('campaign_click_receipts')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->allowDelete(false)
            ->withCustomPredicates(
                select: $scope,
                insert: $scope,
                updateUsing: 'false',
                updateCheck: 'false',
                delete: 'false',
            )
            ->applyToTable();

        $db->unprepared(<<<'SQL'
            REVOKE UPDATE, DELETE ON TABLE sales.campaign_click_receipts FROM crm_core_runtime, crm_core_worker;
            GRANT SELECT ON TABLE sales.campaign_click_receipts TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            ALTER TABLE sales.requests
                DROP CONSTRAINT IF EXISTS requests_campaign_recipient_fk,
                DROP CONSTRAINT IF EXISTS requests_campaign_pair,
                DROP COLUMN IF EXISTS campaign_attributed_at,
                DROP COLUMN IF EXISTS campaign_click_receipt_id,
                DROP COLUMN IF EXISTS campaign_recipient_id;
            DROP TABLE IF EXISTS sales.campaign_click_receipts;
            SQL);
    }
};
