<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\SocKitPanelMigration;
use Illuminate\Database\Connection;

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
        return 'feed';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        assert($db instanceof Connection);
        (new SocKitPanelMigration())->apply($db, true);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        assert($db instanceof Connection);
        (new SocKitPanelMigration())->apply($db, false);
    }
};
