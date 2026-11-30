<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Unit;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Application\AuthorityInOpenTransactionException;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\AccessControl\Infrastructure\Fls\AntiOracleQueryAstGuard;
use FlexCrm\Modules\Tasks\Application\SavedView\SavedViewVisibilityPort;
use FlexCrm\Modules\Tasks\Application\SavedView\Services\SavedViewQueryCompiler;
use FlexCrm\Modules\Tasks\Application\SavedView\Services\SavedViewRowScope;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewCursor;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewTarget;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewVisibility;
use Illuminate\Database\Connection;
use Packman\Data\Laravel\JsonDocuments;
use Packman\Panels\SavedViews\Data\SavedQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

#[Group('WakeupAndSavedViews')]
final class SavedViewQueryCompilerTest extends TestCase
{
    private const string ID = '0194f3a0-0002-7000-8000-000000000003';

    #[DataProvider('hiddenFields')]
    public function testUnknownAndHiddenFieldsHaveTheSameError(array $filter, array $sort): void
    {
        $this->expectException(WireError::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage('The requested query field is unavailable.');
        $this->compiler()->compile($this->view($filter, $sort), SavedViewTarget::Task,
            $this->grant(ResolvedFieldPolicy::resolve(['budget'], ['default_mode' => 'hidden'])));
    }

    /** @return iterable<string, array{array, array}> */
    public static function hiddenFields(): iterable
    {
        foreach (['budget', 'unknown'] as $field) {
            yield "filter {$field}" => [['field' => $field, 'op' => 'eq', 'value' => '1'], []];
            yield "sort {$field}" => [[], [['field' => $field, 'direction' => 'asc']]];
        }
    }

    public function testSparseIndexFilterAndBothCursorPhasesUseBoundValues(): void
    {
        $compiler = $this->compiler();
        $view = $this->view(['field' => 'cost', 'op' => 'gte', 'value' => '10.05'],
            [['field' => 'cost', 'direction' => 'desc'], ['field' => 'title', 'direction' => 'asc']]);
        $grant = $this->grant(ResolvedFieldPolicy::resolve(['cost', 'title'], ['default_mode' => 'read_only']));
        $mapping = ['cost' => ['id' => self::ID, 'type' => 'num']];
        $nonNull = $compiler->compile($view, SavedViewTarget::Task, $grant, $mapping);
        self::assertStringContainsString('EXISTS (SELECT 1 FROM tasks.proc_idx_num', $nonNull->sql);
        self::assertStringContainsString('sort_0 IS NOT NULL', $nonNull->sql);
        self::assertStringNotContainsString('10.05', $nonNull->sql);
        self::assertSame(['task', self::ID, '{"'.self::ID.'"}', 'task', self::ID, '10.05', 50], $nonNull->bindings);

        $null = $compiler->compile($view, SavedViewTarget::Task, $grant, $mapping, $nonNull->nextPhase);
        self::assertStringContainsString('sort_0 IS NULL', $null->sql);
        self::assertNull($null->nextPhase);
        $seek = $compiler->compile($view, SavedViewTarget::Task, $grant, $mapping, new SavedViewCursor('null', self::ID, [null, 'A']));
        self::assertStringContainsString('sort_0 IS NULL AND sort_1 = ?::text', $seek->sql);
        self::assertSame(['A', 'A', self::ID, 50], array_slice($seek->bindings, -4));
        self::assertStringNotContainsString('OFFSET', $seek->sql);
    }

    public function testVisibilityResolvesAtTransactionLevelZero(): void
    {
        $grant = $this->grant(ResolvedFieldPolicy::resolve([], []), ['include_member_of_group' => true]);
        $visibility = $this->createMock(SavedViewVisibilityPort::class);
        $visibility->expects(self::once())->method('resolve')->with($grant, SavedViewTarget::Task)
            ->willReturnCallback(static function (PreparedAuthorization $auth): SavedViewVisibility {
                self::assertSame(0, $auth->connection->transactionLevel());

                return new SavedViewVisibility(memberGroupIds: [self::ID]);
            });
        $query = $this->compiler($visibility)->compile($this->view(), SavedViewTarget::Task, $grant);
        self::assertStringContainsString('p.group_id = ANY(?::uuid[])', $query->sql);
    }

    public function testOpenTransactionIsRejectedBeforeResolvingVisibility(): void
    {
        $db = $this->createStub(Connection::class);
        $db->method('transactionLevel')->willReturn(1);
        $visibility = $this->createMock(SavedViewVisibilityPort::class);
        $visibility->expects(self::never())->method('resolve');
        $this->expectException(AuthorityInOpenTransactionException::class);

        $this->compiler($visibility)->compile($this->view(), SavedViewTarget::Task,
            $this->grant(ResolvedFieldPolicy::resolve([], []), db: $db));
    }

    public function testProcessViewCannotReadAnEntityWithAnotherSlug(): void
    {
        $grant = $this->grant(ResolvedFieldPolicy::resolve([], []), permission: 'sp.cases.view');
        $query = $this->compiler()->compile($this->view(), SavedViewTarget::ProcessRecord, $grant);
        self::assertStringContainsString('e.id = r.entity_def_id AND e.slug = ?', $query->sql);
        self::assertContains('cases', $query->bindings);
    }

    private function compiler(?SavedViewVisibilityPort $visibility = null): SavedViewQueryCompiler
    {
        if ($visibility === null) {
            $visibility = $this->createStub(SavedViewVisibilityPort::class);
            $visibility->method('resolve')->willReturn(new SavedViewVisibility());
        }

        return new SavedViewQueryCompiler(new AntiOracleQueryAstGuard(), new SavedViewRowScope(), $visibility);
    }

    private function grant(ResolvedFieldPolicy $policy, array $condition = [], ?Connection $db = null,
        string $permission = 'tsk.task.view'): PreparedAuthorization
    {
        if ($db === null) {
            $db = $this->createStub(Connection::class);
            $db->method('transactionLevel')->willReturn(0);
        }

        return new PreparedAuthorization($db, self::ID, self::ID, self::ID, 'user',
            self::ID, self::ID, 'owner', self::ID, self::ID, 1, 1, 1, 1, 1, 1, $permission, $policy,
            dataScope: 'company', condition: $condition, companyScopeIds: [self::ID]);
    }

    private function view(array $filter = [], array $sort = []): SavedQuery
    {
        return new SavedQuery('1', JsonDocuments::capture($filter ?: ['op' => 'and', 'args' => []]), $sort, [], null);
    }
}
