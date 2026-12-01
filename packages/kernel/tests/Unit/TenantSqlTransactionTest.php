<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use FlexChassis\Kernel\Database\IsolationLevel;
use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Database\TenantConnectionLostException;
use FlexChassis\Kernel\Database\TenantContextSwitchException;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Kernel\Tests\Support\FakePdo;
use FlexChassis\Kernel\Tests\Support\FakePgConnection;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TenantSqlTransactionTest extends TestCase
{
    private function makeContext(
        string $accountId = '0194f3a0-0002-7000-8000-000000000003',
        string $incarnation = '0194f3a0-0003-7000-8000-000000000004',
        string $scopeId = '0194f3a0-0005-7000-8000-000000000006',
        ScopeMode $mode = ScopeMode::Scoped,
        string $actorId = '0194f3a0-0004-7000-8000-000000000005',
        string $roleId = '0194f3a0-0006-7000-8000-000000000007',
        string $roleSlug = 'sales_manager',
        ?int $statementTimeoutMs = null,
    ): ScopeContext {
        return new ScopeContext(
            gucPrefix: 'tenant_ns',
            accountId: $accountId,
            incarnation: $incarnation,
            scopeId: $scopeId,
            scopeMode: $mode,
            visibleScopeIds: [$scopeId],
            actorId: $actorId,
            activeRoleId: $roleId,
            searchPath: SchemaSearchPath::from(['org', 'access', 'ext']),
            extensionGucs: [
                'ext_cell.tenant_id' => $scopeId,
                'ext_cell.optional_empty' => null,
            ],
            activeRoleSlug: $roleSlug,
            binding: new TenantBindingExpectation(
                resourceRef: 'pg:0194f3a0-0001-7000-8000-000000000001',
                incarnation: $incarnation,
                recoveryGeneration: 'abcdef0123456789abcdef0123456789',
            ),
            statementTimeoutMs: $statementTimeoutMs,
        );
    }

    private function makeConnection(ScopeContext $ctx): FakePgConnection
    {
        $db = new FakePgConnection;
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

    public function test_isolation_level_is_executed_strictly_before_1_rtt_cte_without_25001(): void
    {
        $ctx = $this->makeContext(statementTimeoutMs: 350);
        $db = $this->makeConnection($ctx);
        $db->sessionGucs['ext_cell.optional_empty'] = 'stale';

        $observed = [];
        $result = TenantSqlTransaction::run(
            $db,
            $ctx,
            static function (FakePgConnection $conn) use (&$observed): string {
                $observed['isolation'] = $conn->currentIsolation;
                $observed['gucs'] = $conn->transactionGucs + $conn->sessionGucs;
                $observed['tx_level'] = $conn->transactionLevel();

                return 'ok';
            },
            IsolationLevel::Serializable,
        );

        $this->assertSame('ok', $result);
        $this->assertSame('serializable', $observed['isolation']);
        $this->assertSame(1, $observed['tx_level']);

        // Verify the context CTE follows isolation setup with 0 extra RTT before commit.
        $sqls = array_column($db->executedStatements, 'sql');
        $this->assertSame('BEGIN', $sqls[0]);
        $this->assertSame('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', $sqls[1]);
        $this->assertStringContainsString('WITH binding AS', $sqls[2]);
        $this->assertSame('COMMIT', $sqls[3]);
        $this->assertCount(4, $sqls);

        // Verify all 7 GUCs + search_path + non-null extension GUC + statement_timeout applied in 1 RTT
        $gucs = $observed['gucs'];
        $this->assertSame('org, access, ext, pg_temp', $gucs['search_path']);
        $this->assertSame($ctx->accountId, $gucs['tenant_ns.account_id']);
        $this->assertSame($ctx->scopeId, $gucs['tenant_ns.scope_id']);
        $this->assertSame('scoped', $gucs['tenant_ns.scope_mode']);
        $this->assertSame('{'.$ctx->scopeId.'}', $gucs['tenant_ns.visible_scope_ids']);
        $this->assertSame($ctx->actorId, $gucs['tenant_ns.actor_id']);
        $this->assertSame($ctx->activeRoleId, $gucs['tenant_ns.active_role_id']);
        $this->assertSame('sales_manager', $gucs['tenant_ns.active_role_slug']);
        $this->assertSame($ctx->scopeId, $gucs['ext_cell.tenant_id']);
        $this->assertSame('', $gucs['ext_cell.optional_empty']);
        $this->assertSame('350', $gucs['statement_timeout']);

        // GUC state cleared after commit
        $this->assertSame([], $db->transactionGucs);
        $this->assertSame(0, $db->transactionLevel());
    }

    public function test_read_only_transaction_sets_isolation_and_read_only_before_cte(): void
    {
        $ctx = $this->makeContext();
        $db = $this->makeConnection($ctx);

        $res = TenantSqlTransaction::readOnly($db, $ctx, static fn (): int => 42, IsolationLevel::RepeatableRead);
        $this->assertSame(42, $res);

        $sqls = array_column($db->executedStatements, 'sql');
        $this->assertSame('BEGIN', $sqls[0]);
        $this->assertSame('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY', $sqls[1]);
        $this->assertStringContainsString('WITH binding AS', $sqls[2]);
        $this->assertSame('COMMIT', $sqls[3]);
        $this->assertCount(4, $sqls);
    }

    public function test_nested_read_only_call_inside_writable_transaction_refuses_entry(): void
    {
        $ctx = $this->makeContext();
        $db = $this->makeConnection($ctx);

        $this->expectException(TenantContextSwitchException::class);
        TenantSqlTransaction::run($db, $ctx, function () use ($db, $ctx): void {
            TenantSqlTransaction::readOnly($db, $ctx, fn () => $this->fail('Read-only callback ran inside a writable transaction.'));
        }, IsolationLevel::RepeatableRead);
    }

    public function test_nested_run_with_identical_context_uses_savepoint_and_preserves_outer_tx_on_inner_rollback(): void
    {
        $ctx = $this->makeContext();
        $db = $this->makeConnection($ctx);

        TenantSqlTransaction::run($db, $ctx, function (FakePgConnection $conn) use ($ctx): void {
            $conn->stageWrite('outer_write');

            try {
                TenantSqlTransaction::run($conn, $ctx, function (FakePgConnection $innerConn): void {
                    $this->assertSame(2, $innerConn->transactionLevel());
                    $innerConn->stageWrite('inner_aborted_write');
                    throw new RuntimeException('inner failure');
                });
                $this->fail('Expected inner exception to propagate.');
            } catch (RuntimeException $e) {
                $this->assertSame('inner failure', $e->getMessage());
            }

            // Outer transaction still active at level 1 and ready to commit
            $this->assertSame(1, $conn->transactionLevel());
            $conn->stageWrite('outer_after_inner_rollback');
        });

        $this->assertSame(['outer_write', 'outer_after_inner_rollback'], $db->committedWrites);
        $sqls = array_column($db->executedStatements, 'sql');
        $this->assertContains('SAVEPOINT trans2', $sqls);
        $this->assertContains('ROLLBACK TO SAVEPOINT trans2', $sqls);
        $this->assertSame('COMMIT', $sqls[count($sqls) - 1]);
    }

    public function test_nested_context_switch_throws_logic_exception_immediately(): void
    {
        $ctx1 = $this->makeContext(scopeId: '0194f3a0-0005-7000-8000-000000000006', roleId: '0194f3a0-0006-7000-8000-000000000007', roleSlug: 'manager');
        $diffScope = $this->makeContext(scopeId: '0194f3a0-0005-7000-8000-000000000099', roleId: '0194f3a0-0006-7000-8000-000000000007', roleSlug: 'manager');
        $diffRole = $this->makeContext(scopeId: '0194f3a0-0005-7000-8000-000000000006', roleId: '0194f3a0-0006-7000-8000-000000000088', roleSlug: 'admin');

        foreach ([$diffScope, $diffRole] as $idx => $switchedCtx) {
            $db = $this->makeConnection($ctx1);
            $innerRan = false;

            try {
                TenantSqlTransaction::run($db, $ctx1, static function (FakePgConnection $conn) use ($switchedCtx, &$innerRan): void {
                    TenantSqlTransaction::run($conn, $switchedCtx, static function () use (&$innerRan): void {
                        $innerRan = true;
                    });
                });
                $this->fail("Case {$idx}: expected TenantContextSwitchException.");
            } catch (TenantContextSwitchException $e) {
                $this->assertInstanceOf(LogicException::class, $e);
                $this->assertFalse($innerRan);
            }

            $this->assertSame(0, $db->transactionLevel());
        }
    }

    public function test_unmanaged_outer_transaction_refuses_entry(): void
    {
        $ctx = $this->makeContext();
        $db = $this->makeConnection($ctx);
        $db->beginTransaction();

        try {
            TenantSqlTransaction::run($db, $ctx, static fn (): string => 'never');
            $this->fail('Expected TenantContextSwitchException on unmanaged transaction.');
        } catch (TenantContextSwitchException $e) {
            $this->assertInstanceOf(LogicException::class, $e);
        } finally {
            $db->rollBack();
        }
    }

    public function test_binding_incarnation_mismatch_rolls_back_before_callback_runs(): void
    {
        $ctx = $this->makeContext(incarnation: '0194f3a0-0003-7000-8000-000000000004');
        $db = $this->makeConnection($ctx);
        $db->tenantBinding['incarnation'] = '0194f3a0-0003-7000-8000-000000009999';

        $callbackExecuted = false;
        try {
            TenantSqlTransaction::run($db, $ctx, static function () use (&$callbackExecuted): void {
                $callbackExecuted = true;
            });
            $this->fail('Expected TenantBindingMismatchException.');
        } catch (TenantBindingMismatchException) {
            $this->assertFalse($callbackExecuted);
        }

        $sqls = array_column($db->executedStatements, 'sql');
        $this->assertSame('ROLLBACK', $sqls[count($sqls) - 1]);
        $this->assertSame(0, $db->transactionLevel());
    }

    public function test_mid_transaction_pdo_reconnect_and_backend_pid_drift_fail_closed(): void
    {
        // Case 1: PDO object identity replaced mid-transaction
        $ctx = $this->makeContext();
        $db1 = $this->makeConnection($ctx);

        try {
            TenantSqlTransaction::run($db1, $ctx, static function (FakePgConnection $conn): void {
                $conn->stageWrite('should_not_commit');
                $conn->simulateReconnect(new FakePdo);
            });
            $this->fail('Expected TenantConnectionLostException on PDO replacement.');
        } catch (TenantConnectionLostException) {
            $this->assertSame([], $db1->committedWrites);
        }

        // Case 2: pg_backend_pid() drift detected when strict PID probe is enabled
        $db2 = $this->makeConnection($ctx);
        try {
            TenantSqlTransaction::run(
                $db2,
                $ctx,
                static function (FakePgConnection $conn): void {
                    $conn->backendPid = 9999;
                },
                strictPidProbeOnCommit: true,
            );
            $this->fail('Expected TenantConnectionLostException on backend PID drift.');
        } catch (TenantConnectionLostException) {
            $this->assertSame(0, $db2->transactionLevel());
        }
    }

    public function test_caught_nested_backend_loss_poisons_outer_transaction(): void
    {
        $ctx = $this->makeContext();
        $db = $this->makeConnection($ctx);
        $originalPid = $db->backendPid;

        try {
            TenantSqlTransaction::run($db, $ctx, function () use ($db, $ctx, $originalPid): void {
                $db->stageWrite('should_not_commit');
                $db->backendPid++;
                try {
                    TenantSqlTransaction::run(
                        $db,
                        $ctx,
                        fn () => $this->fail('Nested callback ran on a different backend.'),
                        strictPidProbeOnCommit: true,
                    );
                    $this->fail('Expected nested backend loss.');
                } catch (TenantConnectionLostException) {
                    $db->backendPid = $originalPid;
                }
            });
            $this->fail('Expected outer transaction to stay poisoned.');
        } catch (TenantConnectionLostException) {
            $this->assertSame([], $db->committedWrites);
            $this->assertSame(0, $db->transactionLevel());
        }
    }
}
