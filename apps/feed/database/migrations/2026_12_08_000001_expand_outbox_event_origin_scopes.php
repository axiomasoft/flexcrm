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
        return 'expand';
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
        // Existing carriers can still publish an immutable event with their original "scope" provenance.
        $this->replaceChecks($db, "'control_plane', 'account', 'company', 'department', 'entity', 'vertical', 'scope'", ' NOT VALID');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $this->replaceChecks($db, "'control_plane', 'account', 'scope', 'entity'", '');
    }

    private function replaceChecks(ConnectionInterface $db, string $origins, string $validation): void
    {
        foreach (['events', 'carrier_outbox'] as $table) {
            $db->statement("ALTER TABLE integration.{$table}
                DROP CONSTRAINT {$table}_origin_scope_type_check,
                ADD CONSTRAINT {$table}_origin_scope_type_check CHECK (origin_scope_type IN ({$origins})){$validation}");
        }
    }
};
