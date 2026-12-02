<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Kernel\Database\Sql\SqlStatementAnalyzer;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\TenantSqlGuard;
use Illuminate\Database\Connection;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * Mandatory regression suite for Bug #10:
 * - Zero false positives on column aliases, CTE names, and distinct schema-qualified tables.
 * - Unqualified table references resolve strictly via search_path when available.
 * - warmUpIfIdle() pre-warms RLS metadata in 1 batch query outside TX (0 catalog queries inside TX).
 * - Aborted PostgreSQL transaction SQLSTATE 25P02 is NEVER masked as LogicException.
 */
final class TenantSqlGuardPrecisionAnd25P02Test extends TestCase
{
    public function testAliasesCtesAndOtherSchemasDoNotTriggerFalsePositives(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getName')->willReturn('tenant');

        $guard = new TenantSqlGuard();
        $guard->register('tenant', 'sales', 'deals', 'scope_id');
        $guard->register('tenant', 'schema_a', 'items', 'scope_id');

        // Column alias matching registered table name must NOT match.
        self::assertSame(
            [],
            $guard->targets($connection, SqlStatementAnalyzer::analyze('SELECT id AS deals FROM other.t')),
        );

        // CTE name matching registered table name must NOT match.
        self::assertSame(
            [],
            $guard->targets($connection, SqlStatementAnalyzer::analyze('WITH deals AS (SELECT 1) SELECT * FROM deals')),
        );

        // Explicit schema_b.items must NOT match registered schema_a.items.
        self::assertSame(
            [],
            $guard->targets($connection, SqlStatementAnalyzer::analyze('SELECT * FROM schema_b.items')),
        );

        // Unqualified items with search_path ['schema_b', 'public'] must NOT match schema_a.items.
        self::assertSame(
            [],
            $guard->targets($connection, SqlStatementAnalyzer::analyze('SELECT * FROM items'), ['schema_b', 'public']),
        );

        // Unqualified items with search_path ['schema_a', 'public'] MUST match schema_a.items.
        self::assertSame(
            [['schema' => 'schema_a', 'table' => 'items', 'column' => 'scope_id']],
            $guard->targets($connection, SqlStatementAnalyzer::analyze('SELECT * FROM items'), ['schema_a', 'public']),
        );

        // Explicit sales.deals MUST match sales.deals.
        self::assertSame(
            [['schema' => 'sales', 'table' => 'deals', 'column' => 'scope_id']],
            $guard->targets($connection, SqlStatementAnalyzer::analyze('SELECT * FROM sales.deals WHERE id = ?')),
        );
    }

    public function testWarmUpIfIdleBatchesMetadataInSingleQueryBeforeTransaction(): void
    {
        $batchStmt = $this->createMock(PDOStatement::class);
        $batchStmt->expects(self::once())
            ->method('execute')
            ->with(['{sales,schema_a}', '{deals,items}', '{scope_id,scope_id}'])
            ->willReturn(true);
        $batchStmt->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([
                ['schema_name' => 'sales', 'table_name' => 'deals', 'column_name' => 'scope_id', 'required' => true],
                ['schema_name' => 'schema_a', 'table_name' => 'items', 'column_name' => 'scope_id', 'required' => false],
            ]);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->expects(self::once())->method('prepare')->with(self::callback(static function (string $sql): bool {
            self::assertStringContainsString('ROWS FROM', $sql);
            self::assertSame(3, substr_count($sql, 'pg_catalog.unnest(CAST(? AS text[]))'));
            self::assertStringNotContainsString('pg_catalog.unnest(CAST(? AS text[]),', $sql);

            return true;
        }))->willReturn($batchStmt);

        $connection = $this->createStub(Connection::class);
        $connection->method('getName')->willReturn('tenant');
        $connection->method('getPdo')->willReturn($pdo);

        $guard = new TenantSqlGuard();
        $guard->register('tenant', 'sales', 'deals', 'scope_id');
        $guard->register('tenant', 'schema_a', 'items', 'scope_id');

        $guard->warmUpIfIdle($connection, $pdo);
        // Second call hits cache -> 0 extra prepare/execute calls.
        $guard->warmUpIfIdle($connection, $pdo);

        $context = new ScopeContext(
            gucPrefix: 'tenant',
            accountId: 'acc-1',
            incarnation: 'inc-1',
            scopeId: 'scope-1',
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: ['scope-1'],
            actorId: 'actor-1',
            activeRoleId: 'role-1',
            searchPath: SchemaSearchPath::from(['sales', 'schema_a']),
        );

        // Inside TX, assertAllowed uses cached metadata with 0 additional SQL queries.
        $guard->assertAllowed($connection, $context, [
            ['schema' => 'sales', 'table' => 'deals', 'column' => 'scope_id'],
            ['schema' => 'schema_a', 'table' => 'items', 'column' => 'scope_id'],
        ]);
    }

    public function testAbortedTransaction25P02PdoExceptionIsRethrownWithoutMasking(): void
    {
        $aborted = new PDOException('SQLSTATE[25P02]: In failed sql transaction: 7 ERROR: current transaction is aborted');
        $aborted->errorInfo = ['25P02', 7, 'ERROR: current transaction is aborted'];

        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willThrowException($aborted);

        $connection = $this->createStub(Connection::class);
        $connection->method('getName')->willReturn('tenant');
        $connection->method('getPdo')->willReturn($pdo);

        $guard = new TenantSqlGuard();
        $guard->register('tenant', 'sales', 'deals', 'scope_id');

        $context = new ScopeContext(
            gucPrefix: 'tenant',
            accountId: 'acc-1',
            incarnation: 'inc-1',
            scopeId: 'scope-1',
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: ['scope-1'],
            actorId: 'actor-1',
            activeRoleId: 'role-1',
            searchPath: SchemaSearchPath::from(['sales']),
        );

        try {
            $guard->assertAllowed($connection, $context, [['schema' => 'sales', 'table' => 'deals', 'column' => 'scope_id']]);
            self::fail('Expected PDOException(25P02) to be rethrown.');
        } catch (PDOException $caught) {
            self::assertSame($aborted, $caught);
            self::assertSame('25P02', $caught->errorInfo[0] ?? null);
        }
    }

    public function testSilentErrorMode25P02ThrowsPdoExceptionInsteadOfLogicException(): void
    {
        $stmt = $this->createStub(PDOStatement::class);
        $stmt->method('execute')->willReturn(false);
        $stmt->method('errorCode')->willReturn('25P02');

        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($stmt);

        $connection = $this->createStub(Connection::class);
        $connection->method('getName')->willReturn('tenant');
        $connection->method('getPdo')->willReturn($pdo);

        $guard = new TenantSqlGuard();
        $guard->register('tenant', 'sales', 'deals', 'scope_id');

        $context = new ScopeContext(
            gucPrefix: 'tenant',
            accountId: 'acc-1',
            incarnation: 'inc-1',
            scopeId: 'scope-1',
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: ['scope-1'],
            actorId: 'actor-1',
            activeRoleId: 'role-1',
            searchPath: SchemaSearchPath::from(['sales']),
        );

        try {
            $guard->assertAllowed($connection, $context, [['schema' => 'sales', 'table' => 'deals', 'column' => 'scope_id']]);
            self::fail('Expected PDOException for silent 25P02.');
        } catch (PDOException $caught) {
            self::assertSame('25P02', $caught->errorInfo[0] ?? null);
        } catch (LogicException) {
            self::fail('25P02 must never be converted to LogicException.');
        }
    }
}
