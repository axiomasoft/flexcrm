<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'feed'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function ownerRole(): string { return 'feed_owner'; }
    protected function targetSchema(): string { return 'feed'; }
    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]{32}|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        // One close transition per poll. No plaintext client keys or ballot data.
        $db->unprepared(<<<'SQL'
            ALTER TABLE feed.polls ADD COLUMN close_request_sha256 bytea;
            GRANT UPDATE (close_request_sha256) ON feed.polls TO feed_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Older workers can ignore the nullable receipt during rolling rollback.
    }
};
