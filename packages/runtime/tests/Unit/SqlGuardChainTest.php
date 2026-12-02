<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Kernel\Database\Sql\SqlStatementAnalyzer;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeDescriptor;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\ScopeAncestrySqlGuard;
use FlexChassis\Runtime\SqlGuardChain;
use FlexChassis\Runtime\TenantSqlGuard;
use Illuminate\Database\Connection;
use LogicException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class SqlGuardChainTest extends TestCase
{
    public function testSqlAnalyzerTokenizerSkipsNestedCommentsAndQuotedBodies(): void
    {
        self::assertSame(['select', "''", ',', '"Mixed"', ';', 'truncate', 'sample'],
            SqlStatementAnalyzer::tokenize("SELECT /* nested /* skip */ tail */ \$fn\$DROP DATABASE hidden\$fn\$, \"Mixed\";\n-- line\nTRUNCATE sample"));
    }

    public function testRegisteredTableRejectsUnverifiedFrame(): void
    {
        $connection = new Connection(new PDO('sqlite::memory:'), 'target', '', ['name' => 'tenant', 'driver' => 'pgsql', 'username' => 'tenant_runtime']);
        $guard = new TenantSqlGuard();
        $guard->register('tenant', 'docs', 'records', 'scope_id');
        $analysis = SqlStatementAnalyzer::analyze('WITH q AS (SELECT * FROM "docs"."records") SELECT * FROM q');
        self::assertCount(1, $guard->targets($connection, $analysis));
        $this->expectException(LogicException::class);
        $guard->context($connection);
    }

    public function testChainRefusesConnectionWithoutExplicitRoleBeforeSql(): void
    {
        $connection = new Connection(static function (): never {
            self::fail('A missing role must fail before PDO is resolved.');
        }, 'target', '', ['name' => 'tenant', 'driver' => 'pgsql']);
        (new SqlGuardChain(new ScopeAncestrySqlGuard(), new StateMachineSqlGuard(), new TenantSqlGuard()))->attach($connection);
        $this->expectExceptionMessage('explicit login role');
        $connection->select('SELECT 1');
    }

    public function testScopeAncestryGuardRejectsMultiScopeWithoutActiveScopeInVisibleSet(): void
    {
        $guard = new ScopeAncestrySqlGuard();
        $valid = new ScopeContext(
            gucPrefix: 'tenant',
            accountId: 'acc-1',
            incarnation: 'inc-1',
            scopeId: 'comp-1',
            scopeMode: ScopeMode::HoldingSubtree,
            visibleScopeIds: ['comp-1', 'comp-2'],
            actorId: 'actor-1',
            activeRoleId: 'role-1',
            searchPath: SchemaSearchPath::from(['docs']),
        );
        $guard->assertAllowed($valid);

        $invalid = new ScopeContext(
            gucPrefix: 'tenant',
            accountId: 'acc-1',
            incarnation: 'inc-1',
            scopeId: 'comp-3',
            scopeMode: ScopeMode::HoldingAll,
            visibleScopeIds: ['comp-1', 'comp-2'],
            actorId: 'actor-1',
            activeRoleId: 'role-1',
            searchPath: SchemaSearchPath::from(['docs']),
        );
        $this->expectException(LogicException::class);
        $guard->assertAllowed($invalid);
    }

    public function testTenantSqlGuardCachesMetadataPerConnectionSchemaTableColumnAndEnforcesNullableRule(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->with(['docs', 'records', 'scope_id'])->willReturn(true);
        $statement->expects(self::once())->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn(['required' => true]);

        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn($statement);

        $connection = $this->createStub(Connection::class);
        $connection->method('getName')->willReturn('tenant');
        $connection->method('getPdo')->willReturn($pdo);

        $guard = new TenantSqlGuard();
        $guard->register('tenant', 'docs', 'records', 'scope_id');
        $targets = [['schema' => 'docs', 'table' => 'records', 'column' => 'scope_id']];

        $scoped = new ScopeContext(
            gucPrefix: 'tenant',
            accountId: 'acc-1',
            incarnation: 'inc-1',
            scopeId: 'comp-1',
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: ['comp-1'],
            actorId: 'actor-1',
            activeRoleId: 'role-1',
            searchPath: SchemaSearchPath::from(['docs']),
        );
        // Second call must hit WeakMap metadata cache (prepare/execute called only once).
        $guard->assertAllowed($connection, $scoped, $targets);
        $guard->assertAllowed($connection, $scoped, $targets);

        $nullable = new ScopeContext(
            gucPrefix: 'tenant',
            accountId: 'acc-1',
            incarnation: 'inc-1',
            scopeId: null,
            scopeMode: ScopeMode::System,
            visibleScopeIds: [],
            actorId: null,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['docs']),
            scopeDescriptor: ScopeDescriptor::nullable('scope', 'scope_id', null),
        );
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires a non-null scope');
        $guard->assertAllowed($connection, $nullable, $targets);
    }

    public function testStateMachineSqlGuardBlocksDirectStatusMutationInChain(): void
    {
        $identityRow = $this->createStub(PDOStatement::class);
        $identityRow->method('fetch')->willReturn([
            'database' => 'target', 'login' => 'tenant_worker', 'role' => 'tenant_worker',
            'rolsuper' => false, 'rolbypassrls' => false, 'rolcanlogin' => true,
        ]);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($identityRow);

        $connection = new Connection($pdo, 'target', '', ['name' => 'tenant', 'driver' => 'pgsql', 'username' => 'tenant_worker']);
        $chain = new SqlGuardChain(new ScopeAncestrySqlGuard(), new StateMachineSqlGuard(), new TenantSqlGuard());
        $chain->protectState('tenant', 'docs.records', ['status']);
        $chain->attach($connection);

        $this->expectException(DirectStateMutationException::class);
        $connection->update('UPDATE docs.records SET status = ?', ['closed']);
    }
}
