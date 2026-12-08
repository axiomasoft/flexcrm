<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'feed';
    }

    public function ddlPhase(): string
    {
        return 'validate';
    }

    protected function ownerRole(): string
    {
        return 'feed_owner';
    }

    protected function targetSchema(): string
    {
        return 'integration';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        foreach (['events', 'carrier_outbox'] as $table) {
            $db->statement("ALTER TABLE integration.{$table} VALIDATE CONSTRAINT {$table}_origin_scope_type_check");
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // The expand step owns the checks. Validation changes no stored row or write policy.
    }
};
