<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    // CONCURRENTLY must run on the direct migrator connection between the two transactions.
    public $withinTransaction = false;

    public function cell(): string
    {
        return 'messenger';
    }

    protected function ownerRole(): string
    {
        return 'messenger_owner';
    }

    protected function targetSchema(): string
    {
        return 'messenger';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->transaction(static function (ConnectionInterface $db): void {
            if (!$db->scalar(<<<'SQL'
                SELECT EXISTS (SELECT 1 FROM pg_catalog.pg_constraint
                    WHERE conrelid = 'messenger.channel_scopes'::regclass AND conname = 'channel_scopes_project_private')
                SQL)) {
                $db->unprepared(<<<'SQL'
                    ALTER TABLE messenger.channel_scopes
                        ADD COLUMN project_id uuid,
                        ADD CONSTRAINT channel_scopes_project_private CHECK (
                            project_id IS NULL OR (company_id IS NOT NULL AND visibility_scope = 'company_private' AND channel_kind = 'team_private')
                        ) NOT VALID
                    SQL);
            }
        });

        $index = static fn () => $db->selectOne(<<<'SQL'
            SELECT i.indisvalid AND i.indisready AS ready,
                i.indrelid = 'messenger.channel_scopes'::regclass AND i.indisunique
                AND i.indnkeyatts = 2 AND pg_catalog.pg_get_indexdef(i.indexrelid, 1, true) = 'company_id'
                AND pg_catalog.pg_get_indexdef(i.indexrelid, 2, true) = 'project_id'
                AND pg_catalog.pg_get_expr(i.indpred, i.indrelid) = '(project_id IS NOT NULL)' AS matches
            FROM pg_catalog.pg_index i
            WHERE i.indexrelid = pg_catalog.to_regclass('messenger.channel_scopes_company_project_uidx')
            SQL);
        $existing = $index();
        if ($existing !== null && $existing->matches !== true) {
            throw new LogicException('Unexpected project channel index definition.');
        }
        if ($existing !== null && !$existing->ready) {
            $db->statement('DROP INDEX CONCURRENTLY messenger.channel_scopes_company_project_uidx');
        }
        if (!$existing?->ready) {
            $db->statement(<<<'SQL'
                CREATE UNIQUE INDEX CONCURRENTLY channel_scopes_company_project_uidx
                    ON messenger.channel_scopes (company_id, project_id) WHERE project_id IS NOT NULL
                SQL);
        }
        $installed = $index();
        if (!$installed?->ready || !$installed->matches) {
            throw new LogicException('Project channel index is not ready.');
        }

        $db->transaction(static function (ConnectionInterface $db): void {
            $db->statement('ALTER TABLE messenger.channel_scopes VALIDATE CONSTRAINT channel_scopes_project_private');
        });
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Disable provisioning and retain the channel binding for N−1 readers.');
    }
};
