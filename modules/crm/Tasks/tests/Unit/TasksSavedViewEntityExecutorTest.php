<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Unit;

use Closure;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CompiledFilterQuery;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CursorPage;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldDefinition;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterQuerySpec;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SanitizedViewQuery;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemoryEntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Infrastructure\Sql\PgFilterAstCompiler;
use FlexCrm\Modules\Tasks\Infrastructure\Panels\TasksSavedViewEntityExecutor;
use FlexCMS\Sdk\Entity\EntityTypeKey;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCMS\Sdk\ValueObjects\UuidV7;
use Generator;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[Group('WakeupAndSavedViews')]
final class TasksSavedViewEntityExecutorTest extends TestCase
{
    public function test_executes_compiled_pg_filter_ast_query_with_positional_bindings_and_string_literals(): void
    {
        $taskType = EntityTypeKey::fromString('tasks.task');
        $catalog = new InMemoryEntityFieldCatalog();
        $catalog->registerEntity(
            $taskType,
            'tasks.tsk_tasks',
            [
                new EntityFieldDefinition('title', 'title', 'text'),
                new EntityFieldDefinition('status', 'status', 'text'),
                new EntityFieldDefinition(
                    'priority',
                    'priority',
                    'bigint',
                    conditionalFlsSql: "r.note <> 'it''s \$1'",
                ),
                new EntityFieldDefinition('secret_notes', 'secret_notes', 'text'),
            ],
        );

        $compiler = new PgFilterAstCompiler($catalog);
        $spec = FilterQuerySpec::fromArrays(
            filterAst: [
                'combinator' => 'and',
                'items' => [
                    ['field' => 'title', 'op' => 'contains', 'value' => 'Budget $1'],
                    ['field' => 'status', 'op' => 'in', 'value' => ['open', 'blocked']],
                    ['field' => 'priority', 'op' => 'gte', 'value' => 2],
                ],
            ],
            sortSpec: [
                ['field' => 'priority', 'direction' => 'desc'],
            ],
            displayFields: ['title', 'status', 'priority', 'secret_notes'],
            creatorTimezone: 'UTC',
        );

        $cursorId = '0194f3a0-1000-7000-8000-000000000042';
        $page = new CursorPage(limit: 2, afterId: $cursorId, sortValues: [5]);
        $compiled = $compiler->compile(
            $taskType,
            new SanitizedViewQuery($spec, maskedFields: ['secret_notes']),
            $page,
        );

        $capturedSql = '';
        /** @var list<mixed> $capturedBindings */
        $capturedBindings = [];
        $capturedUseReadPdo = true;

        $row1Id = '0194f3a0-1000-7000-8000-000000000101';
        $row2Id = '0194f3a0-1000-7000-8000-000000000102';
        $conn = $this->makeCapturingConnection(
            rowsToReturn: [
                (object) ['id' => $row1Id, 'title' => 'Budget $1 Q4', 'status' => 'open', 'priority' => 4, 'secret_notes' => '***'],
                ['id' => $row2Id, 'title' => 'Budget $1 Q1', 'status' => 'blocked', 'priority' => 3, 'secret_notes' => '***'],
            ],
            capturedSql: $capturedSql,
            capturedBindings: $capturedBindings,
            capturedUseReadPdo: $capturedUseReadPdo,
        );

        $executor = new TasksSavedViewEntityExecutor($conn);
        self::assertTrue($executor->supports($taskType));

        $result = $executor->execute($taskType, $compiled, $page, $this->makeContext());

        self::assertFalse($capturedUseReadPdo);
        self::assertStringContainsString("'***'::text AS \"secret_notes\"", $capturedSql);
        self::assertStringContainsString("r.note <> 'it''s \$1'", $capturedSql);
        self::assertStringContainsString("ILIKE ?::text ESCAPE '\\'", $capturedSql);
        self::assertStringContainsString('IN (?::text, ?::text)', $capturedSql);
        self::assertStringContainsString('LIMIT ?', $capturedSql);
        self::assertSame(8, substr_count($capturedSql, '?'));
        self::assertStringNotContainsString('$', str_replace("r.note <> 'it''s \$1'", '', $capturedSql));
        // PgFilterAstCompiler::compileCursorSeek() appends an unused trailing $8 for the final id column,
        // so toPositionalBindings() skips $8 and binds $9 (limit = 2) to the 8th positional '?'.
        self::assertSame(['%Budget $1%', 'open', 'blocked', 2, 5, 5, $cursorId, 2], $capturedBindings);

        self::assertCount(2, $result['rows']);
        self::assertSame($row1Id, $result['rows'][0]['id']);
        self::assertSame($row2Id, $result['rows'][1]['id']);
        self::assertSame($row2Id, $result['next_cursor']);
    }

    public function test_preserves_dollar_tokens_inside_string_literals_and_throws_on_missing_binding(): void
    {
        $taskType = EntityTypeKey::fromString('tasks.task');
        $capturedSql = '';
        /** @var list<mixed> $capturedBindings */
        $capturedBindings = [];
        $capturedUseReadPdo = true;

        $conn = $this->makeCapturingConnection(
            rowsToReturn: [],
            capturedSql: $capturedSql,
            capturedBindings: $capturedBindings,
            capturedUseReadPdo: $capturedUseReadPdo,
        );

        $executor = new TasksSavedViewEntityExecutor(static fn (): ConnectionInterface => $conn);
        $query = new CompiledFilterQuery(
            sql: "SELECT '*** \$1 literal'::text AS \"secret\", r.\"id\" FROM \"tasks\".\"tsk_tasks\" r WHERE r.\"title\" = \$1 AND r.\"status\" = \$2 LIMIT \$1",
            whereClause: 'r."title" = $1 AND r."status" = $2',
            orderByClause: 'r."id" ASC',
            bindings: ['alpha', 'open'],
            selectColumns: ['secret', 'id'],
            maskedFields: ['secret'],
        );

        $result = $executor->execute($taskType, $query, new CursorPage(limit: 10), $this->makeContext());
        self::assertSame([], $result['rows']);
        self::assertNull($result['next_cursor']);
        self::assertSame(
            "SELECT '*** \$1 literal'::text AS \"secret\", r.\"id\" FROM \"tasks\".\"tsk_tasks\" r WHERE r.\"title\" = ? AND r.\"status\" = ? LIMIT ?",
            $capturedSql,
        );
        self::assertSame(['alpha', 'open', 'alpha'], $capturedBindings);

        $missingQuery = new CompiledFilterQuery(
            sql: 'SELECT r."id" FROM "tasks"."tsk_tasks" r WHERE r."title" = $1 AND r."status" = $2',
            whereClause: 'r."title" = $1 AND r."status" = $2',
            orderByClause: 'r."id" ASC',
            bindings: ['only-one'],
            selectColumns: ['id'],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing SQL binding for placeholder "$2".');
        $executor->execute($taskType, $missingQuery, new CursorPage(limit: 10), $this->makeContext());
    }

    private function makeContext(): OperationContext
    {
        $companyId = '0194f3a0-0102-7000-8000-000000000002';

        return new OperationContext(
            appId: 'crm',
            accountId: UuidV7::fromString('0194f3a0-0101-7000-8000-000000000001'),
            activeScopeId: UuidV7::fromString($companyId),
            scopeMode: 'scoped',
            visibleScopeIds: [$companyId],
            actorId: UuidV7::fromString('0194f3a0-0103-7000-8000-000000000003'),
            activeRoleId: UuidV7::fromString('0194f3a0-0104-7000-8000-000000000004'),
            scopePath: 'hq.tasks',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('0194f3a0-0105-7000-8000-000000000005'),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadline: hrtime(true) + 5_000_000_000,
            channel: 'in_process',
        );
    }

    /**
     * @param list<mixed> $rowsToReturn
     * @param list<mixed> $capturedBindings
     */
    private function makeCapturingConnection(
        array $rowsToReturn,
        string &$capturedSql,
        array &$capturedBindings,
        bool &$capturedUseReadPdo,
    ): ConnectionInterface {
        return new class($rowsToReturn, $capturedSql, $capturedBindings, $capturedUseReadPdo) implements ConnectionInterface {
            /** @var list<mixed> */
            private array $rows;

            private string $sqlRef;

            /** @var list<mixed> */
            private array $bindingsRef;

            private bool $useReadPdoRef;

            /**
             * @param list<mixed> $rows
             * @param list<mixed> $bindingsRef
             */
            public function __construct(
                array $rows,
                string &$sqlRef,
                array &$bindingsRef,
                bool &$useReadPdoRef,
            ) {
                $this->rows = $rows;
                $this->sqlRef = &$sqlRef;
                $this->bindingsRef = &$bindingsRef;
                $this->useReadPdoRef = &$useReadPdoRef;
            }

            public function table($table, $as = null)
            {
                throw new RuntimeException('Unused.');
            }

            public function raw($value)
            {
                return $value;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $this->sqlRef = $query;
                /** @var list<mixed> $normalizedBindings */
                $normalizedBindings = array_values($bindings);
                $this->bindingsRef = $normalizedBindings;
                $this->useReadPdoRef = $useReadPdo;

                return $this->rows;
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                yield from [];
            }

            public function insert($query, $bindings = []): bool
            {
                return true;
            }

            public function update($query, $bindings = []): int
            {
                return 0;
            }

            public function delete($query, $bindings = []): int
            {
                return 0;
            }

            public function statement($query, $bindings = []): bool
            {
                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                return 0;
            }

            public function unprepared($query): bool
            {
                return true;
            }

            public function prepareBindings(array $bindings): array
            {
                return $bindings;
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                return $callback($this);
            }

            public function beginTransaction(): void {}

            public function commit(): void {}

            public function rollBack($toLevel = null): void {}

            public function transactionLevel(): int
            {
                return 0;
            }

            public function pretend(Closure $callback): array
            {
                return [];
            }

            public function getDatabaseName(): string
            {
                return 'acc_test';
            }
        };
    }
}
