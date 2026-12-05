<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Tests;

use FlexChassis\Testing\ServiceComponentTestCase;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;

#[Group('pg19')]
final class ProxymaBaseWebhookEgressRlsTest extends ServiceComponentTestCase
{
    public function test_proxyma_tables_are_owned_and_force_all_four_rls_policies(): void
    {
        $tables = $this->runtimeConnection()->select(<<<'SQL'
            SELECT c.relname, c.relrowsecurity, c.relforcerowsecurity, c.relowner::regrole::text AS owner,
                ARRAY(SELECT p.polcmd::text FROM pg_catalog.pg_policy p WHERE p.polrelid = c.oid
                    AND 'ai_gateway_runtime'::regrole::oid = ANY(p.polroles) ORDER BY p.polcmd) AS runtime_commands,
                ARRAY(SELECT role::regrole::text FROM pg_catalog.pg_policy p, unnest(p.polroles) role
                    WHERE p.polrelid = c.oid AND p.polcmd = '*' ORDER BY role) AS all_command_roles
            FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE c.relkind = 'r' AND (
                (n.nspname = 'ai_pxm' AND (c.relname ~ '^pxm_' OR c.relname = 'webhook_delivery_receipts'))
                OR (n.nspname = 'ai' AND c.relname = 'ai_llm_dispatch_guards')
            )
            SQL);
        self::assertCount(34, $tables);
        foreach ($tables as $table) {
            self::assertTrue($table->relrowsecurity, $table->relname);
            self::assertTrue($table->relforcerowsecurity, $table->relname);
            self::assertSame('ai_gateway_owner', $table->owner);
            self::assertSame('{a,d,r,w}', $table->runtime_commands);
            self::assertSame('{ai_gateway_maintenance}', $table->all_command_roles);
        }
    }

    public function test_proxyma_installs_no_relations_or_routines_in_public(): void
    {
        self::assertSame([], $this->runtimeConnection()->select(<<<'SQL'
            SELECT relname AS name FROM pg_catalog.pg_class WHERE relnamespace = 'public'::regnamespace
                AND (relname ~ '^pxm_' OR relname IN ('webhook_delivery_receipts', 'webhook_delivery_attempts'))
            UNION ALL
            SELECT proname AS name FROM pg_catalog.pg_proc WHERE pronamespace = 'public'::regnamespace AND proname ~ '^pxm_'
            SQL));
    }

    public function test_guard_budget_and_receipt_rows_require_both_account_and_company_context(): void
    {
        $db = $this->runtimeConnection();
        $account = (string) Str::uuid7();
        $company = (string) Str::uuid7();
        $scope = 'webhook-subscription:'.Str::uuid7();
        $db->beginTransaction();
        try {
            $setScope = static fn (string $account, string $company) => $db->selectOne(
                "SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true)", [$account, $company], false,
            );
            $setScope($account, $company);
            $db->table('ai_pxm.pxm_budgets')->insert(['tenant_key' => "$account:$company", 'scope_key' => $scope,
                'emission_interval_us' => 1000, 'burst' => 1, 'max_inflight' => 1, 'mandatory' => true]);
            $delivery = (string) Str::uuid7();
            $db->table('ai_pxm.webhook_delivery_receipts')->insert([
                'tenant_key' => "$account:$company", 'delivery_id' => $delivery, 'idempotency_key' => $delivery,
                'request_digest' => str_repeat('a', 64), 'delivery_digest' => str_repeat('b', 64),
            ]);
            $db->table('ai.ai_llm_dispatch_guards')->insert([
                'company_id' => $company, 'run_id' => $delivery, 'attempt_key' => $delivery,
                'cllm_metering_record_id' => $delivery, 'tariffler_reservation_id' => $delivery, 'dispatch_state' => 'authorized',
            ]);
            $queries = [
                [$db->table('ai_pxm.pxm_budgets')->where('scope_key', $scope), ['burst' => 2]],
                [$db->table('ai_pxm.webhook_delivery_receipts')->where('delivery_id', $delivery), ['receipt' => '{}']],
                [$db->table('ai.ai_llm_dispatch_guards')->where('attempt_key', $delivery), ['dispatch_state' => 'denied']],
            ];
            foreach ($queries as [$query]) {
                self::assertSame(1, $query->count());
            }
            foreach ([[$account, (string) Str::uuid7()], [$account, ''], ['', $company], ['', '']] as $claims) {
                $setScope(...$claims);
                foreach ($queries as [$query, $update]) {
                    self::assertSame(0, $query->count());
                    self::assertSame(0, $query->update($update));
                }
            }
        } finally {
            $db->rollBack();
        }
    }

    public function test_s21_registers_no_vendor_migration_paths(): void
    {
        self::assertFalse(config('packman.schema.auto_load_migrations'));
        $migrator = $this->app->make(Migrator::class);
        $hostPath = realpath($this->app->databasePath('migrations'));
        foreach ($migrator->paths() as $path) {
            self::assertSame($hostPath, realpath($path), $path);
        }
    }
}
