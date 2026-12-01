<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Tests;

use FlexChassis\Testing\ServiceComponentTestCase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;

#[Group('pg19')]
final class ProxymaBaseWebhookEgressRlsTest extends ServiceComponentTestCase
{
    public function test_proxyma_tables_are_owned_and_force_all_four_rls_policies(): void
    {
        $tables = $this->runtimeConnection()->select(<<<'SQL'
            SELECT c.relname, c.relrowsecurity, c.relforcerowsecurity, c.relowner::regrole::text AS owner,
                ARRAY(SELECT p.polcmd::text FROM pg_catalog.pg_policy p WHERE p.polrelid = c.oid ORDER BY p.polcmd) AS commands
            FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'ai_pxm' AND c.relkind = 'r' AND c.relname ~ '^pxm_'
            SQL);
        self::assertCount(32, $tables);
        foreach ($tables as $table) {
            self::assertTrue($table->relrowsecurity, $table->relname);
            self::assertTrue($table->relforcerowsecurity, $table->relname);
            self::assertSame('ai_gateway_owner', $table->owner);
            self::assertSame('{a,d,r,w}', $table->commands);
        }
    }

    public function test_budget_rows_disappear_without_company_context_or_across_companies(): void
    {
        $db = $this->runtimeConnection();
        $account = (string) Str::uuid7();
        $company = (string) Str::uuid7();
        $scope = 'webhook-subscription:'.Str::uuid7();
        $db->beginTransaction();
        try {
            $setScope = static fn (string $value) => $db->selectOne(
                "SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true)", [$account, $value], false,
            );
            $setScope($company);
            $db->table('ai_pxm.pxm_budgets')->insert(['tenant_key' => "$account:$company", 'scope_key' => $scope,
                'emission_interval_us' => 1000, 'burst' => 1, 'max_inflight' => 1, 'mandatory' => true]);
            $query = $db->table('ai_pxm.pxm_budgets')->where('scope_key', $scope);
            self::assertSame(1, $query->count());
            $setScope((string) Str::uuid7());
            self::assertSame(0, $query->count());
            $setScope('');
            self::assertSame(0, $query->count());
        } finally {
            $db->rollBack();
        }
    }
}
