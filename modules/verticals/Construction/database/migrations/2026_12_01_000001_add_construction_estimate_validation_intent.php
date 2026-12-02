<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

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
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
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
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            ALTER TABLE vert_construction.cns_estimates
                DROP CONSTRAINT IF EXISTS cns_validation_intent_complete,
                DROP COLUMN IF EXISTS validation_agenthub_job_id,
                DROP COLUMN IF EXISTS validation_source_sha256,
                DROP COLUMN IF EXISTS validation_source_ref,
                DROP COLUMN IF EXISTS validation_actor_id,
                DROP COLUMN IF EXISTS validation_dispatch_after,
                DROP COLUMN IF EXISTS validation_operation_id;
            SQL);
    }
};
