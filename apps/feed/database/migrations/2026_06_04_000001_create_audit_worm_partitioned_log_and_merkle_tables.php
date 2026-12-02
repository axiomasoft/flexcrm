<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\AuditSchema;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'feed';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'feed_owner';
    }

    protected function targetSchema(): string
    {
        return 'audit';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        (new AuditSchema())->install($db);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Audit history must be retired through the signed archive lifecycle.');
    }
};
