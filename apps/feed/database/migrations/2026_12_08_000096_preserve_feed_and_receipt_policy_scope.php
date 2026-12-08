<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedPolicies;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    /** Matches the journaled receipt predicate for reads, inserts and expired-key replacement. */
    private const string ACTOR = "account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
        AND actor_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)";

    public function cell(): string
    {
        return 'feed';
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
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $this->assignFeedDenials($db, FeedPolicies::SERVICE_ROLES);
        $account = FeedPolicies::ACCOUNT;
        $actor = FeedPolicies::ACTOR;
        $role = FeedPolicies::ROLE;
        $company = FeedPolicies::companyPredicate('stream_entries.company_id', false);
        // IS NOT DISTINCT FROM cannot schema-qualify ltree equality in a pg_dump.
        $db->statement(<<<SQL
            ALTER POLICY tenant_insert ON feed.stream_entries WITH CHECK (
                {$account} AND (current_user = 'feed_worker' OR ({$actor} IS NOT NULL AND {$role} IS NOT NULL))
                AND ({$company}) AND EXISTS (
                    SELECT FROM feed.post_meta p
                     WHERE p.post_id = stream_entries.post_id
                       AND p.company_id IS NOT DISTINCT FROM stream_entries.company_id
                       AND p.surface_kind = stream_entries.surface_kind AND p.author_id = stream_entries.author_id
                       AND p.group_id IS NOT DISTINCT FROM stream_entries.group_id
                       AND ((p.dept_path IS NULL AND stream_entries.dept_path IS NULL) OR p.dept_path OPERATOR(ext.=) stream_entries.dept_path)
                       AND p.kind = stream_entries.kind AND p.requires_ack = stream_entries.requires_ack
                )
            )
            SQL);
        $scope = self::ACTOR;
        $db->unprepared(<<<SQL
            DROP POLICY operation_actor ON integration.idempotency_keys;
            CREATE POLICY operation_actor_read ON integration.idempotency_keys FOR SELECT TO feed_owner USING ({$scope});
            CREATE POLICY operation_actor_insert ON integration.idempotency_keys FOR INSERT TO feed_owner WITH CHECK ({$scope});
            CREATE POLICY operation_actor_update ON integration.idempotency_keys FOR UPDATE TO feed_owner USING ({$scope}) WITH CHECK ({$scope});
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $this->assignFeedDenials($db, 'PUBLIC');
        $scope = self::ACTOR;
        $db->unprepared(<<<SQL
            DROP POLICY operation_actor_read ON integration.idempotency_keys;
            DROP POLICY operation_actor_insert ON integration.idempotency_keys;
            DROP POLICY operation_actor_update ON integration.idempotency_keys;
            CREATE POLICY operation_actor ON integration.idempotency_keys FOR ALL TO feed_owner USING ({$scope});
            SQL);
    }

    private function assignFeedDenials(ConnectionInterface $db, string $roles): void
    {
        $db->unprepared(<<<SQL
            DO \$\$
            DECLARE entry record;
            BEGIN
                FOR entry IN SELECT tablename, policyname FROM pg_catalog.pg_policies
                    WHERE schemaname = 'feed' AND policyname IN ('tenant_deny_update','tenant_deny_delete')
                LOOP
                    EXECUTE pg_catalog.format('ALTER POLICY %I ON feed.%I TO {$roles}', entry.policyname, entry.tablename);
                END LOOP;
            END \$\$;
            SQL);
    }
};
