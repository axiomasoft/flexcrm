<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Kernel\Tests\Support\FakePgConnection;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ScopeContextVisibleOrderNestedTxTest extends TestCase
{
    /**
     * @param array<array-key, mixed> $visibleScopeIds
     * @param array<array-key, mixed> $extensionGucs
     */
    private function makeContext(
        array $visibleScopeIds,
        ?int $statementTimeoutMs = null,
        array $extensionGucs = ['ext.flag' => '1'],
    ): ScopeContext {
        $incarnation = '0194f3a0-0003-7000-8000-000000000004';

        return new ScopeContext(
            gucPrefix: 'tenant_ns',
            accountId: '0194f3a0-0002-7000-8000-000000000003',
            incarnation: $incarnation,
            scopeId: 'a',
            scopeMode: ScopeMode::HoldingSubtree,
            visibleScopeIds: $visibleScopeIds,
            actorId: '0194f3a0-0004-7000-8000-000000000005',
            activeRoleId: '0194f3a0-0006-7000-8000-000000000007',
            searchPath: SchemaSearchPath::from(['org', 'access', 'ext']),
            extensionGucs: $extensionGucs,
            activeRoleSlug: 'holding_viewer',
            binding: new TenantBindingExpectation(
                resourceRef: 'pg:0194f3a0-0001-7000-8000-000000000001',
                incarnation: $incarnation,
                recoveryGeneration: 'abcdef0123456789abcdef0123456789',
            ),
            statementTimeoutMs: $statementTimeoutMs,
        );
    }

    /**
     * @param array<array-key, mixed> $visibleScopeIds
     * @param array<array-key, mixed> $extensionGucs
     */
    #[TestWith([['a', 1], [], 'visibleScopeIds entries'])]
    #[TestWith([[], ['flag'], 'Invalid extension GUC key'])]
    #[TestWith([[], ['ext.flag' => ['nested']], 'must be a string or null'])]
    public function test_malformed_scope_entries_raise_a_context_validation_error(
        array $visibleScopeIds,
        array $extensionGucs,
        string $message,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $this->makeContext($visibleScopeIds, extensionGucs: $extensionGucs);
    }

    public function test_nested_transaction_allows_reordered_or_duplicate_visible_scope_ids(): void
    {
        $outerCtx = $this->makeContext(['a', 'b']);
        $innerCtx = $this->makeContext(['b', 'a', 'b']);

        $this->assertSame(['a', 'b'], $outerCtx->visibleScopeIds);
        $this->assertSame(['a', 'b'], $innerCtx->visibleScopeIds);
        $this->assertSame('{a,b}', $innerCtx->visibleScopeIdsPgArrayLiteral());
        $this->assertTrue($outerCtx->matchesTransactionIdentity($innerCtx));

        $db = new FakePgConnection;
        $db->tenantBinding = [
            'singleton' => true,
            'protocol' => 'tenant.binding/1',
            'owner_id' => 'tenant-postgres',
            'resource_ref' => $outerCtx->binding->resourceRef,
            'incarnation' => $outerCtx->incarnation,
            'recovery_generation' => $outerCtx->binding->recoveryGeneration,
        ];

        $result = TenantSqlTransaction::run($db, $outerCtx, static function (FakePgConnection $conn) use ($innerCtx): string {
            return TenantSqlTransaction::run($conn, $innerCtx, static function (FakePgConnection $nestedConn): string {
                return 'level-'.$nestedConn->transactionLevel();
            });
        });

        $this->assertSame('level-2', $result);
        $sqls = array_column($db->executedStatements, 'sql');
        $this->assertContains('SAVEPOINT trans2', $sqls);
        $this->assertSame('COMMIT', $sqls[count($sqls) - 1]);
    }

    public function test_with_statement_timeout_ms_returns_immutable_clone_preserving_all_fields(): void
    {
        $base = $this->makeContext(['b', 'a'], statementTimeoutMs: null);
        $withTimeout = $base->withStatementTimeoutMs(450);

        $this->assertNotSame($base, $withTimeout);
        $this->assertNull($base->statementTimeoutMs);
        $this->assertSame(450, $withTimeout->statementTimeoutMs);
        $this->assertSame($withTimeout, $withTimeout->withStatementTimeoutMs(450));

        // All other fields must be preserved identically
        $this->assertSame($base->gucPrefix, $withTimeout->gucPrefix);
        $this->assertSame($base->accountId, $withTimeout->accountId);
        $this->assertSame($base->incarnation, $withTimeout->incarnation);
        $this->assertSame($base->scopeId, $withTimeout->scopeId);
        $this->assertSame($base->scopeMode, $withTimeout->scopeMode);
        $this->assertSame($base->visibleScopeIds, $withTimeout->visibleScopeIds);
        $this->assertSame($base->actorId, $withTimeout->actorId);
        $this->assertSame($base->activeRoleId, $withTimeout->activeRoleId);
        $this->assertSame($base->activeRoleSlug, $withTimeout->activeRoleSlug);
        $this->assertSame($base->searchPath->toSetConfigValue(), $withTimeout->searchPath->toSetConfigValue());
        $this->assertSame($base->extensionGucs, $withTimeout->extensionGucs);
        $this->assertSame($base->scopeGucNoun, $withTimeout->scopeGucNoun);
        $this->assertTrue($base->scopeDescriptor->equals($withTimeout->scopeDescriptor));
        $this->assertSame($base->binding, $withTimeout->binding);
        $this->assertSame($base->verifyBinding, $withTimeout->verifyBinding);

        $this->expectException(InvalidArgumentException::class);
        $base->withStatementTimeoutMs(0);
    }
}
