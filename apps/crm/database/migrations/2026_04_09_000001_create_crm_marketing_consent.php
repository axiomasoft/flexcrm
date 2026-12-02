<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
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


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = DB::connection($this->connection);
        $db->unprepared(<<<'SQL'
            CREATE TABLE crm.marketing_consents (
                company_id uuid NOT NULL,
                recipient_id uuid NOT NULL,
                list_id uuid NOT NULL,
                granted_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                revoked_at timestamptz,
                PRIMARY KEY (company_id, recipient_id, list_id)
            );
            CREATE TABLE crm.marketing_suppressions (
                company_id uuid NOT NULL,
                recipient_id uuid NOT NULL,
                list_id uuid NOT NULL,
                reason text NOT NULL CHECK (reason IN ('unsubscribe', 'hard_bounce', 'complaint')),
                lift_mode text NOT NULL CHECK (lift_mode = CASE reason WHEN 'unsubscribe' THEN 'resubscribe' ELSE 'manual_only' END),
                PRIMARY KEY (company_id, recipient_id, list_id)
            );
            CREATE TABLE crm.marketing_delivery_intents (
                company_id uuid NOT NULL,
                recipient_id uuid NOT NULL,
                list_id uuid NOT NULL,
                delivery_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                cancelled_at timestamptz,
                PRIMARY KEY (company_id, delivery_id)
            );
            CREATE INDEX marketing_delivery_recipient_idx
                ON crm.marketing_delivery_intents (company_id, recipient_id, list_id)
                WHERE cancelled_at IS NULL;
            SQL);

        foreach (['marketing_consents', 'marketing_suppressions', 'marketing_delivery_intents'] as $table) {
            $db->unprepared(<<<SQL
                ALTER TABLE crm.$table ENABLE ROW LEVEL SECURITY;
                ALTER TABLE crm.$table FORCE ROW LEVEL SECURITY;
                REVOKE ALL ON crm.$table FROM PUBLIC;
                GRANT SELECT, INSERT, UPDATE ON crm.$table TO crm_core_runtime, crm_core_worker;
                CREATE POLICY marketing_company_scope ON crm.$table TO crm_core_runtime, crm_core_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
                SQL);
        }
        $db->unprepared('GRANT DELETE ON crm.marketing_suppressions TO crm_core_runtime, crm_core_worker');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        DB::connection($this->connection)->unprepared(
            'DROP TABLE crm.marketing_delivery_intents, crm.marketing_suppressions, crm.marketing_consents',
        );
    }
};
