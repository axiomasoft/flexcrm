<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Runtime\ScopeAncestrySqlGuard;
use FlexChassis\Runtime\SqlGuardChain;
use FlexChassis\Runtime\TenantSqlGuard;
use Illuminate\Database\Connection;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * Mandatory regression suite for Bug #7:
 * - SqlGuardChain enforces StateMachineSqlGuard::DEFAULT_PROTECTED_TABLES ('*' => ['status', 'stage_id', 'state'])
 *   on freshly attached connections WITHOUT any protectState() calls.
 * - protectState() merges per-table columns with default wildcard protection without wiping '*'.
 * - PostgresIdentity::verifyOnce() caches identity verification per PDO handle.
 */
final class SqlGuardChainDefaultProtectionTest extends TestCase
{
    public function testFreshlyAttachedConnectionWithoutProtectStateBlocksDefaultStateColumns(): void
    {
        [$connection] = $this->makeGuardedConnection();

        foreach ([
            "UPDATE any_table SET status = 'archived'",
            "UPDATE sales.deals SET stage_id = 'stage-2'",
            "INSERT INTO jobs (id, state) VALUES ('1', 'queued') ON CONFLICT (id) DO UPDATE SET state = 'done'",
        ] as $sql) {
            try {
                $connection->update($sql);
                self::fail("Expected DirectStateMutationException for SQL: {$sql}");
            } catch (DirectStateMutationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testProtectStateMergesCustomColumnsWithDefaultWildcardProtectionAndVerifyOnceCachesIdentity(): void
    {
        [$connection, $stateGuard, $identityQueries] = $this->makeGuardedConnection(
            static function (SqlGuardChain $chain): void {
                $chain->protectState('tenant', 'orders', ['payment_state']);
            }
        );

        // Non-protected column updates pass; identity query runs once across all statements on the same PDO.
        $connection->update("UPDATE orders SET memo = 'ok'");
        $connection->update("UPDATE other_table SET title = 'ok'");
        self::assertSame(1, $identityQueries->count);

        // Custom per-table protected column is blocked outside StateMachine::fire().
        try {
            $connection->update("UPDATE orders SET payment_state = 'paid'");
            self::fail('Expected DirectStateMutationException on custom protected column orders.payment_state.');
        } catch (DirectStateMutationException) {
            $this->addToAssertionCount(1);
        }

        // Default wildcard protection ('*' => ['status', 'stage_id', 'state']) remains active on all tables!
        try {
            $connection->update("UPDATE unrelated_items SET status = 'closed'");
            self::fail('Expected DirectStateMutationException on default wildcard column unrelated_items.status.');
        } catch (DirectStateMutationException) {
            $this->addToAssertionCount(1);
        }

        try {
            $connection->update("UPDATE orders SET state = 'cancelled'");
            self::fail('Expected DirectStateMutationException on default wildcard column orders.state.');
        } catch (DirectStateMutationException) {
            $this->addToAssertionCount(1);
        }

        // Authorized StateMachineSqlGuard frame inside an active transaction permits exact table only.
        $connection->beginTransaction();
        try {
            $stateGuard->runGuarded('Order', ['orders'], static function () use ($connection): void {
                $connection->update("UPDATE orders SET payment_state = 'paid', status = 'fulfilled'");
            }, $connection);
        } finally {
            $connection->rollBack();
        }

        self::assertSame(1, $identityQueries->count, 'PostgresIdentity::verifyOnce must execute pg_roles check only once per PDO.');
    }

    public function testFreshConnectionFirstOperationBeginTransactionWarmsUpMetadataBeforeBegin(): void
    {
        $trace = [];
        $inTx = false;

        $identityStmt = $this->createStub(PDOStatement::class);
        $identityStmt->method('fetch')->willReturn([
            'database' => 'target_db',
            'login' => 'cell_runtime',
            'role' => 'cell_runtime',
            'rolsuper' => false,
            'rolbypassrls' => false,
            'rolcanlogin' => true,
            'rolcreatedb' => false,
            'rolcreaterole' => false,
            'rolreplication' => false,
        ]);

        $batchStmt = $this->createMock(PDOStatement::class);
        $batchStmt->expects(self::once())
            ->method('execute')
            ->with(['{sales}', '{deals}', '{scope_id}'])
            ->willReturn(true);
        $batchStmt->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([
                ['schema_name' => 'sales', 'table_name' => 'deals', 'column_name' => 'scope_id', 'required' => true],
            ]);

        $selectStmt = $this->createStub(PDOStatement::class);
        $selectStmt->method('execute')->willReturn(true);
        $selectStmt->method('fetchAll')->willReturn([]);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });
        $pdo->expects(self::once())->method('query')->willReturnCallback(static function () use (&$trace, &$inTx, $identityStmt): PDOStatement {
            self::assertFalse($inTx, 'Identity verification must run before BEGIN.');
            $trace[] = 'identity';

            return $identityStmt;
        });
        $pdo->expects(self::exactly(2))->method('prepare')->willReturnCallback(static function (string $sql) use (&$trace, &$inTx, $batchStmt, $selectStmt): PDOStatement {
            if (str_contains($sql, 'pg_catalog.unnest')) {
                self::assertFalse($inTx, 'warmUpIfIdle() must run BEFORE BEGIN when first operation is beginTransaction().');
                $trace[] = 'warmup';

                return $batchStmt;
            }
            self::assertTrue($inTx, 'Domain query must run inside TX without extra catalog probes.');
            $trace[] = 'query';

            return $selectStmt;
        });
        $pdo->expects(self::once())->method('beginTransaction')->willReturnCallback(static function () use (&$trace, &$inTx): bool {
            $inTx = true;
            $trace[] = 'begin';

            return true;
        });
        $pdo->expects(self::once())->method('rollBack')->willReturnCallback(static function () use (&$trace, &$inTx): bool {
            $inTx = false;
            $trace[] = 'rollback';

            return true;
        });

        $connection = new Connection($pdo, 'target_db', '', [
            'name' => 'tenant',
            'driver' => 'pgsql',
            'username' => 'cell_runtime',
        ]);

        $tenantGuard = new TenantSqlGuard();
        $tenantGuard->register('tenant', 'sales', 'deals', 'scope_id');
        $chain = new SqlGuardChain(new ScopeAncestrySqlGuard(), new StateMachineSqlGuard(), $tenantGuard);
        $chain->attach($connection);

        $connection->beginTransaction();
        try {
            $context = new \FlexChassis\Kernel\Scope\ScopeContext(
                gucPrefix: 'tenant',
                accountId: 'acc-1',
                incarnation: 'inc-1',
                scopeId: 'scope-1',
                scopeMode: \FlexChassis\Kernel\Scope\ScopeMode::Scoped,
                visibleScopeIds: ['scope-1'],
                actorId: 'actor-1',
                activeRoleId: 'role-1',
                searchPath: \FlexChassis\Kernel\Scope\SchemaSearchPath::from(['sales']),
            );
            $tenantGuard->within($connection, $context, static function () use ($connection): void {
                $connection->select('SELECT * FROM sales.deals WHERE id = ?', [1]);
            });
        } finally {
            $connection->rollBack();
        }

        self::assertSame(['identity', 'warmup', 'begin', 'query', 'rollback'], $trace);
    }

    /**
     * @param (callable(SqlGuardChain): void)|null $configure
     * @return array{0: Connection, 1: StateMachineSqlGuard, 2: object{count: int}}
     */
    private function makeGuardedConnection(?callable $configure = null): array
    {
        $counter = new class {
            public int $count = 0;
        };

        $identityStmt = $this->createStub(PDOStatement::class);
        $identityStmt->method('fetch')->willReturn([
            'database' => 'target_db',
            'login' => 'cell_runtime',
            'role' => 'cell_runtime',
            'rolsuper' => false,
            'rolbypassrls' => false,
            'rolcanlogin' => true,
            'rolcreatedb' => false,
            'rolcreaterole' => false,
            'rolreplication' => false,
        ]);

        $writeStmt = $this->createStub(PDOStatement::class);
        $writeStmt->method('execute')->willReturn(true);
        $writeStmt->method('rowCount')->willReturn(1);

        $inTx = false;
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturnCallback(static function () use ($counter, $identityStmt): PDOStatement {
            $counter->count++;

            return $identityStmt;
        });
        $pdo->method('prepare')->willReturn($writeStmt);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = true;

            return true;
        });
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });

        $connection = new Connection($pdo, 'target_db', '', [
            'name' => 'tenant',
            'driver' => 'pgsql',
            'username' => 'cell_runtime',
        ]);

        $stateGuard = new StateMachineSqlGuard();
        $chain = new SqlGuardChain(new ScopeAncestrySqlGuard(), $stateGuard, new TenantSqlGuard());
        if ($configure !== null) {
            $configure($chain);
        }
        $chain->attach($connection);

        return [$connection, $stateGuard, $counter];
    }
}
