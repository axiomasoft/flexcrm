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
        return 'vertical';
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
        $db = DB::connection($this->getConnection());
        if ($db->transactionLevel() !== 1 || !$db->scalar(
            "SELECT pg_catalog.current_setting('server_version_num')::integer / 10000 = 19", [], false,
        )) {
            throw new RuntimeException('Construction migration requires a PostgreSQL 19 transaction.');
        }
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL ROLE crm_core_migrator;
            ALTER TABLE vert_construction.cns_estimates
                ADD COLUMN validation_operation_id uuid,
                ADD COLUMN validation_actor_id uuid,
                ADD COLUMN validation_dispatch_after timestamptz,
                ADD COLUMN validation_source_ref text,
                ADD COLUMN validation_source_sha256 char(64),
                ADD COLUMN validation_agenthub_job_id uuid,
                ADD CONSTRAINT cns_validation_intent_complete CHECK (
                    (validation_operation_id IS NULL AND validation_actor_id IS NULL
                        AND validation_dispatch_after IS NULL AND validation_source_ref IS NULL
                        AND validation_source_sha256 IS NULL AND validation_agenthub_job_id IS NULL)
                    OR (validation_operation_id IS NOT NULL AND validation_actor_id IS NOT NULL
                        AND validation_source_ref IS NOT NULL
                        AND validation_source_sha256 IS NOT NULL
                        AND validation_source_sha256 ~ '^[0-9a-f]{64}$'));
            RESET ROLE;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = DB::connection($this->getConnection());
        $db->unprepared(<<<'SQL'
            SET LOCAL ROLE crm_core_migrator;
            ALTER TABLE vert_construction.cns_estimates
                DROP CONSTRAINT cns_validation_intent_complete,
                DROP COLUMN validation_agenthub_job_id,
                DROP COLUMN validation_source_sha256,
                DROP COLUMN validation_source_ref,
                DROP COLUMN validation_actor_id,
                DROP COLUMN validation_dispatch_after,
                DROP COLUMN validation_operation_id;
            RESET ROLE;
            SQL);
    }
};
