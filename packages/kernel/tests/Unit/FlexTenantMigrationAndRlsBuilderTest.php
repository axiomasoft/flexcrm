<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Tests\Support\FakePgConnection;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class FlexTenantMigrationAndRlsBuilderTest extends TestCase
{
    public function test_rls_policy_builder_generates_enable_force_and_four_initplan_policies_without_for_all(): void
    {
        $statements = RlsPolicyBuilder::enforceScopedRls(
            schema: 'sales',
            table: 'deals',
            scopeColumn: 'tenant_scope_id',
            activeScopeGuc: 'tenant.active_scope_id',
            visibleScopesGuc: 'tenant.visible_scope_ids',
            modeGuc: 'tenant.scope_mode',
        );

        $this->assertCount(6, $statements);
        $this->assertSame('ALTER TABLE "sales"."deals" ENABLE ROW LEVEL SECURITY;', $statements[0]);
        $this->assertSame('ALTER TABLE "sales"."deals" FORCE ROW LEVEL SECURITY;', $statements[1]);

        $this->assertStringContainsString('FOR SELECT USING', $statements[2]);
        $this->assertStringContainsString('FOR INSERT WITH CHECK', $statements[3]);
        $this->assertStringContainsString('FOR UPDATE USING', $statements[4]);
        $this->assertStringContainsString('WITH CHECK', $statements[4]);
        $this->assertStringContainsString('FOR DELETE USING', $statements[5]);

        $expectedUuidInitPlan = "(SELECT pg_catalog.nullif(pg_catalog.current_setting('tenant.active_scope_id', true), '')::uuid)";
        $this->assertStringContainsString($expectedUuidInitPlan, $statements[2]);
        $this->assertStringContainsString($expectedUuidInitPlan, $statements[3]);
        $this->assertStringContainsString($expectedUuidInitPlan, $statements[4]);
        $this->assertStringContainsString($expectedUuidInitPlan, $statements[5]);

        $joined = implode("\n", $statements);
        $this->assertStringNotContainsString('FOR ALL', $joined);

        // Alias method must produce identical parameterized DDL
        $aliasStatements = RlsPolicyBuilder::enforceCompanyScopedRls(
            schema: 'sales',
            table: 'deals',
            scopeColumn: 'tenant_scope_id',
            activeScopeGuc: 'tenant.active_scope_id',
            visibleScopesGuc: 'tenant.visible_scope_ids',
            modeGuc: 'tenant.scope_mode',
        );
        $this->assertSame($statements, $aliasStatements);

        // Nullable scope uses IS NOT DISTINCT FROM on writes and IS NULL on reads
        $nullableStatements = RlsPolicyBuilder::enforceScopedRls(
            schema: 'sales',
            table: 'notes',
            scopeColumn: 'tenant_scope_id',
            activeScopeGuc: 'tenant.active_scope_id',
            visibleScopesGuc: 'tenant.visible_scope_ids',
            modeGuc: 'tenant.scope_mode',
            nullableScope: true,
        );
        $this->assertStringContainsString('"tenant_scope_id" IS NULL', $nullableStatements[2]);
        $this->assertStringContainsString('IS NOT DISTINCT FROM', $nullableStatements[3]);
    }

    public function test_rls_policy_builder_rejects_sql_injection_in_identifiers_and_gucs(): void
    {
        $invalidCalls = [
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales; DROP TABLE x', 'deals', 'scope_id', 'app.a', 'app.v', 'app.m'),
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales', 'deals"--', 'scope_id', 'app.a', 'app.v', 'app.m'),
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales', 'deals', 'scope_id OR 1=1', 'app.a', 'app.v', 'app.m'),
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales', 'deals', 'scope_id', "app.a'); DROP TABLE x;--", 'app.v', 'app.m'),
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales', 'deals', 'scope_id', 'no_dot_guc', 'app.v', 'app.m'),
            static fn (): array => RlsPolicyBuilder::enforceScopedRls('sales', 'deals', 'scope_id', 'app.a', 'app.v', 'app.m', false, null, 'bad_fn(1)'),
        ];

        foreach ($invalidCalls as $call) {
            try {
                $call();
                $this->fail('Expected InvalidArgumentException for unsafe identifier or GUC.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_flex_tenant_migration_allows_tenant_and_template_dbs_and_switches_local_role(): void
    {
        foreach (['acc_0123456789abcdef', 'template_flexcrm_v1'] as $allowedDb) {
            $db = new FakePgConnection;
            $db->databaseName = $allowedDb;
            $ranUp = false;

            $migration = new class($db, $ranUp) extends FlexTenantMigration {
                public function __construct(
                    private readonly ConnectionInterface $conn,
                    private bool &$flag,
                ) {}

                protected function ownerRole(): string
                {
                    return 'sales_owner';
                }

                protected function targetSchema(): string
                {
                    return 'sales';
                }

                protected function resolveTenantConnection(): ConnectionInterface
                {
                    return $this->conn;
                }

                protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
                {
                    $this->flag = true;
                    $rls->applyScopedRls(
                        table: 'deals',
                        scopeColumn: 'scope_id',
                        activeScopeGuc: 'tenant.scope_id',
                        visibleScopesGuc: 'tenant.visible_scope_ids',
                        modeGuc: 'tenant.scope_mode',
                    );
                }

                protected function downTenant(ConnectionInterface $db): void
                {
                    $db->statement('DROP TABLE IF EXISTS "sales"."deals"');
                }
            };

            $migration->up();

            $this->assertTrue($ranUp);
            $sqls = array_column($db->executedStatements, 'sql');
            $this->assertSame('SET LOCAL ROLE "sales_owner"', $sqls[0]);
            $this->assertSame("SET LOCAL lock_timeout = '5s'", $sqls[1]);
            $this->assertSame("SET LOCAL statement_timeout = '60s'", $sqls[2]);
            $this->assertSame('ALTER TABLE "sales"."deals" ENABLE ROW LEVEL SECURITY;', $sqls[3]);
            $this->assertSame('ALTER TABLE "sales"."deals" FORCE ROW LEVEL SECURITY;', $sqls[4]);
        }
    }

    public function test_flex_tenant_migration_rejects_control_or_system_databases_and_non_null_connection(): void
    {
        foreach (['postgres', 'flexcrm_control'] as $forbiddenDb) {
            $db = new FakePgConnection;
            $db->databaseName = $forbiddenDb;

            $migration = new class($db) extends FlexTenantMigration {
                public function __construct(private readonly ConnectionInterface $conn) {}

                protected function ownerRole(): string { return 'sales_owner'; }

                protected function targetSchema(): string { return 'sales'; }

                protected function resolveTenantConnection(): ConnectionInterface { return $this->conn; }

                protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void {}

                protected function downTenant(ConnectionInterface $db): void {}
            };

            try {
                $migration->up();
                $this->fail("Expected LogicException for non-tenant database {$forbiddenDb}.");
            } catch (LogicException $e) {
                $this->assertStringContainsString($forbiddenDb, $e->getMessage());
            }
        }

        // Non-null $connection override must be rejected
        $db = new FakePgConnection;
        $db->databaseName = 'acc_0123456789abcdef';
        $badConnMigration = new class($db) extends FlexTenantMigration {
            protected $connection = 'pgsql';

            public function __construct(private readonly ConnectionInterface $conn) {}

            protected function ownerRole(): string { return 'sales_owner'; }

            protected function targetSchema(): string { return 'sales'; }

            protected function resolveTenantConnection(): ConnectionInterface { return $this->conn; }

            protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void {}

            protected function downTenant(ConnectionInterface $db): void {}
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('$connection must remain null');
        $badConnMigration->up();
    }
}
