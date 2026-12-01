<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use FlexChassis\Kernel\Database\IsolationLevel;
use FlexChassis\Kernel\Database\TenantConnectionLostException;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Kernel\Tests\Support\FakePdo;
use FlexChassis\Kernel\Tests\Support\FakePgConnection;
use PDO;
use PHPUnit\Framework\TestCase;

final class TenantTransactionPoisonPersistenceAndRttTest extends TestCase
{
    private function makeContext(): ScopeContext
    {
        $incarnation = '0194f3a0-0003-7000-8000-000000000004';
        $scopeId = '0194f3a0-0005-7000-8000-000000000006';

        return new ScopeContext(
            gucPrefix: 'tenant_ns',
            accountId: '0194f3a0-0002-7000-8000-000000000003',
            incarnation: $incarnation,
            scopeId: $scopeId,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$scopeId],
            actorId: '0194f3a0-0004-7000-8000-000000000005',
            activeRoleId: '0194f3a0-0006-7000-8000-000000000007',
            searchPath: SchemaSearchPath::from(['org', 'access', 'ext']),
            activeRoleSlug: 'sales_manager',
            binding: new TenantBindingExpectation(
                resourceRef: 'pg:0194f3a0-0001-7000-8000-000000000001',
                incarnation: $incarnation,
                recoveryGeneration: 'abcdef0123456789abcdef0123456789',
            ),
            statementTimeoutMs: 350,
        );
    }

    private function makeConnection(ScopeContext $ctx, ?FakePdo $pdo = null): FakePgConnection
    {
        $db = new FakePgConnection($pdo);
        $db->tenantBinding = [
            'singleton' => true,
            'protocol' => 'tenant.binding/1',
            'owner_id' => 'tenant-postgres',
            'resource_ref' => $ctx->binding?->resourceRef ?? 'pg:default',
            'incarnation' => $ctx->incarnation,
            'recovery_generation' => $ctx->binding?->recoveryGeneration ?? 'abcdef0123456789abcdef0123456789',
        ];

        return $db;
    }

    public function test_poison_persists_across_transactions_until_explicit_clear_poison(): void
    {
        $ctx = $this->makeContext();
        $pdo = new FakePdo;
        $db = $this->makeConnection($ctx, $pdo);

        // Trigger mid-transaction transport loss (lost inTransaction state on PDO)
        try {
            TenantSqlTransaction::run($db, $ctx, static function () use ($pdo): void {
                $pdo->simulatedInTransaction = false;
            });
            $this->fail('Expected TenantConnectionLostException when PDO leaves transaction.');
        } catch (TenantConnectionLostException) {
            $this->assertTrue(TenantSqlTransaction::isPoisoned($pdo));
        }

        // Subsequent run on the SAME PDO must fail immediately BEFORE issuing BEGIN
        $statementCountBefore = count($db->executedStatements);
        try {
            TenantSqlTransaction::run($db, $ctx, fn () => $this->fail('Poisoned PDO must never execute callback.'));
            $this->fail('Expected TenantConnectionLostException on poisoned PDO reuse.');
        } catch (TenantConnectionLostException) {
            $this->assertSame($statementCountBefore, count($db->executedStatements));
        }

        // Only explicit clearPoison (called after ConnectionHygiene::resetAll DISCARD ALL) clears poison
        TenantSqlTransaction::clearPoison($pdo);
        $this->assertFalse(TenantSqlTransaction::isPoisoned($pdo));

        $result = TenantSqlTransaction::run($db, $ctx, static fn (): string => 'recovered');
        $this->assertSame('recovered', $result);
    }

    public function test_happy_path_issues_zero_extra_backend_pid_rtt_and_enforces_fm09_order(): void
    {
        $ctx = $this->makeContext();
        $db = $this->makeConnection($ctx);

        $result = TenantSqlTransaction::run(
            $db,
            $ctx,
            static function (FakePgConnection $conn, ScopeContext $resolvedCtx): string {
                return TenantSqlTransaction::run(
                    $conn,
                    $resolvedCtx,
                    static fn (): string => 'nested-ok',
                );
            },
            IsolationLevel::Serializable,
        );

        $this->assertSame('nested-ok', $result);

        $sqls = array_column($db->executedStatements, 'sql');
        $this->assertSame('BEGIN', $sqls[0]);
        $this->assertSame('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', $sqls[1]);
        $this->assertStringContainsString('WITH binding AS', $sqls[2]);
        $this->assertSame('SAVEPOINT trans2', $sqls[3]);
        $this->assertSame('COMMIT', $sqls[4]);
        $this->assertCount(5, $sqls);

        $pidProbeQueries = array_filter(
            $sqls,
            static fn (string $sql): bool => $sql === 'SELECT pg_catalog.pg_backend_pid() AS backend_pid',
        );
        $this->assertCount(0, $pidProbeQueries);
    }

    public function test_cross_tx_silent_reconnect_on_reused_pdo_detects_pid_change_and_poisons_pdo(): void
    {
        $ctx = $this->makeContext();
        $pdo = new FakePdo;
        $db = $this->makeConnection($ctx, $pdo);
        $db->backendPid = 4242;

        // First TX records knownBackendPid = 4242 in WeakMap<PDO, TransportHealth>
        $first = TenantSqlTransaction::run($db, $ctx, static fn (): string => 'tx1');
        $this->assertSame('tx1', $first);
        $this->assertFalse(TenantSqlTransaction::isPoisoned($pdo));

        // Silent backend PID change on the exact same PDO handle between TX1 and TX2
        $db->backendPid = 9001;

        try {
            TenantSqlTransaction::run($db, $ctx, fn () => $this->fail('Callback must not run after silent PID drift.'));
            $this->fail('Expected TenantConnectionLostException on silent cross-TX backend PID change.');
        } catch (TenantConnectionLostException $e) {
            $this->assertStringContainsString('4242', $e->getMessage());
            $this->assertStringContainsString('9001', $e->getMessage());
            $this->assertTrue(TenantSqlTransaction::isPoisoned($pdo));
            $this->assertSame(0, $db->transactionLevel());
        }
    }

    public function test_custom_initializer_and_explicit_assert_same_backend(): void
    {
        $ctx = $this->makeContext();
        $pdo = new FakePdo;
        $db = $this->makeConnection($ctx, $pdo);

        $initializerCalled = false;
        $value = TenantSqlTransaction::run(
            $db,
            null,
            static function (FakePgConnection $conn, ScopeContext $resolved) use ($ctx): string {
                TenantSqlTransaction::assertSameBackend($conn);

                return $resolved->accountId === $ctx->accountId ? 'custom-ok' : 'mismatch';
            },
            customInitializer: static function (PDO $boundPdo) use ($ctx, $pdo, &$initializerCalled): array {
                $initializerCalled = ($boundPdo === $pdo);

                return ['context' => $ctx, 'backendPid' => 4242];
            },
        );

        $this->assertTrue($initializerCalled);
        $this->assertSame('custom-ok', $value);

        // assertSameBackend() must execute a real pg_backend_pid() query
        $sqls = array_column($db->executedStatements, 'sql');
        $this->assertContains('SELECT pg_catalog.pg_backend_pid() AS backend_pid', $sqls);
    }
}
