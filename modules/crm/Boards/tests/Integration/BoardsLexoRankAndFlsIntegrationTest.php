<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\Boards\Application\Actions\ConfigureBoardColumnsAction;
use FlexCrm\Modules\Boards\Application\Actions\ConfigureBoardColumnsInput;
use FlexCrm\Modules\Boards\Application\Actions\MoveBoardCardAction;
use FlexCrm\Modules\Boards\Application\Actions\MoveBoardCardInput;
use FlexCrm\Modules\Boards\Application\Actions\PlanSprintAction;
use FlexCrm\Modules\Boards\Application\Actions\PlanSprintInput;
use FlexCrm\Modules\Boards\Application\Actions\RebalanceColumnWindowAction;
use FlexCrm\Modules\Boards\Application\Actions\RebalanceColumnWindowInput;
use FlexCrm\Modules\Boards\Application\Queries\GetBoardCardsInput;
use FlexCrm\Modules\Boards\Application\Queries\GetBoardCardsQuery;
use FlexCrm\Modules\Boards\Application\Queries\ListBoardsInput;
use FlexCrm\Modules\Boards\Application\Queries\ListBoardsQuery;
use FlexCrm\Modules\Boards\Application\Services\BoardAutomationTriggerBridge;
use FlexCrm\Modules\Boards\Application\Services\StageBackedMoveCoordinator;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardAggregatePolicyResolver;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardPositionRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardColumnRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\ColumnAggregateCalculator;
use FlexCrm\Modules\Boards\Domain\Contracts\StageTransitionGateway;
use FlexCrm\Modules\Boards\Domain\Entities\Board;
use FlexCrm\Modules\Boards\Domain\Entities\BoardCardPosition;
use FlexCrm\Modules\Boards\Domain\Entities\BoardColumn;
use FlexCrm\Modules\Boards\Domain\Services\BoardColumnResolver;
use FlexCrm\Modules\Boards\Domain\Services\FractionalRankAllocator;
use FlexCrm\Modules\Boards\Infrastructure\BoardsModuleManifest;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgBoardCardPositionRepository;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgBoardColumnRepository;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgBoardRepository;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgColumnAggregateQuery;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Generator;
use Illuminate\Database\ConnectionInterface;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class BoardsLexoRankAndFlsIntegrationTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-7101-7000-8000-000000000001';

    private const string COMPANY_ID = '0194f3a0-7102-7000-8000-000000000002';

    private const string ACTOR_ID = '0194f3a0-7103-7000-8000-000000000003';

    public function test_personal_plan_coalesce_and_rebalance_window_skip_locked(): void
    {
        // 1. Verify PG 19 boards migration DDL (`autovacuum_parallel_workers = 2`, `COLLATE "C"`, NO `UNIQUE (column_id, rank_key)`, 4-policy InitPlan RLS)
        $migration = require dirname(__DIR__, 5).'/apps/crm/database/migrations/2026_12_03_000005_create_boards_schema.php';
        /** @var list<string> $emittedSql */
        $emittedSql = [];
        $recordingConn = $this->createSqlRecordingConnection($emittedSql);
        $upTenant = new ReflectionMethod($migration, 'upTenant');
        $upTenant->invoke($migration, $recordingConn, new RlsPolicyBuilder($recordingConn, 'boards'));

        $joinedSql = implode("\n", $emittedSql);
        self::assertStringContainsString('WITH (autovacuum_parallel_workers = 2)', $joinedSql);
        self::assertStringContainsString('rank_key text COLLATE "C" NOT NULL', $joinedSql);
        self::assertStringContainsString('ENABLE ROW LEVEL SECURITY', $joinedSql);
        self::assertStringContainsString('FORCE ROW LEVEL SECURITY', $joinedSql);
        self::assertDoesNotMatchRegularExpression('/UNIQUE\s*\([^)]*column_id[^)]*rank_key/i', $joinedSql);

        // 2. Live PG 19 verification of `COALESCE` personal_plan projection + `FOR UPDATE SKIP LOCKED` window rebalance when provisioned
        $livePdos = $this->tryConnectLivePg19();
        if ($livePdos !== null) {
            [$adminPdo, $runtimePdo] = $livePdos;
            $adminConn = $this->wrapPdo($adminPdo);
            $adminPdo->beginTransaction();
            try {
                $adminPdo->exec('SET LOCAL ROLE crm_core_owner');
                $upTenant->invoke($migration, $adminConn, new RlsPolicyBuilder($adminConn, 'boards'));
                $adminPdo->commit();
            } catch (\Throwable $e) {
                if ($adminPdo->inTransaction()) {
                    $adminPdo->rollBack();
                }
                throw $e;
            }

            $runtimeConn = $this->wrapPdo($runtimePdo);
            $pgBoardRepo = new PgBoardRepository($runtimeConn);
            $pgColRepo = new PgBoardColumnRepository($runtimeConn);
            $pgPosRepo = new PgBoardCardPositionRepository($runtimeConn);
            $allocator = new FractionalRankAllocator();
            $configureAction = new ConfigureBoardColumnsAction($pgBoardRepo, $pgColRepo, $allocator);
            $rebalanceAction = new RebalanceColumnWindowAction($pgPosRepo, $allocator);
            $ctx = $this->makeContext();
            $personalBoardId = KernelUuidV7::generate();

            try {
                $runtimePdo->beginTransaction();
                $this->applyPgGucs($runtimePdo, self::ACCOUNT_ID, self::COMPANY_ID, self::ACTOR_ID);

                $cfgOut = $configureAction->execute(
                    ConfigureBoardColumnsInput::fromColumns(
                        boardId: $personalBoardId,
                        columns: [
                            ['title' => 'Не спланированы', 'is_default_unplanned' => true],
                            ['title' => 'Сделаю сегодня', 'is_default_unplanned' => false],
                        ],
                        boardTitle: 'Мой план',
                        columnMode: 'personal_plan',
                        entityType: 'sp.work_item',
                    ),
                    $ctx,
                );
                $unplannedColId = (string) $cfgOut->columns[0]['column_id'];
                $todayColId = (string) $cfgOut->columns[1]['column_id'];

                $taskUnpositioned = KernelUuidV7::generate();
                $taskPositioned = KernelUuidV7::generate();
                $longKey = str_repeat('U', 70); // > 64 bytes
                $pgPosRepo->upsertPosition(new BoardCardPosition(
                    boardId: $personalBoardId,
                    entityType: 'sp.work_item',
                    entityId: $taskPositioned,
                    companyId: self::COMPANY_ID,
                    columnId: $todayColId,
                    rankKey: $longKey,
                ));

                $projected = $pgPosRepo->projectPersonalPlanCards($personalBoardId, [
                    ['entity_type' => 'sp.work_item', 'entity_id' => $taskUnpositioned],
                    ['entity_type' => 'sp.work_item', 'entity_id' => $taskPositioned],
                ]);
                self::assertCount(2, $projected);

                $rebOut = $rebalanceAction->execute(new RebalanceColumnWindowInput($personalBoardId, $todayColId, 512), $ctx);
                self::assertSame(1, $rebOut->rebalancedCount);
                self::assertLessThanOrEqual(5, $rebOut->maxKeyLengthAfter);
                $runtimePdo->commit();
            } finally {
                if ($runtimePdo->inTransaction()) {
                    $runtimePdo->rollBack();
                }
                $adminPdo->beginTransaction();
                $adminPdo->exec('SET LOCAL ROLE crm_core_owner');
                $del = $adminPdo->prepare('DELETE FROM boards.boards WHERE id = ?::uuid');
                $del->execute([$personalBoardId]);
                $adminPdo->commit();
            }
        }

        // 3. Deterministic end-to-end verification of `personal_plan` COALESCE (0 notifications), `PlanSprintAction`, and `RebalanceColumnWindowAction` (W <= 512, >64 bytes -> <=5 bytes)
        $fixture = $this->createInMemoryBoardsFixture();
        $ctx = $this->makeContext();
        $boardId = KernelUuidV7::generate();

        $configured = $fixture['configureAction']->execute(
            ConfigureBoardColumnsInput::fromColumns(
                boardId: $boardId,
                columns: [
                    ['title' => 'Не спланированы', 'is_default_unplanned' => true],
                    ['title' => 'На неделе', 'is_default_unplanned' => false],
                ],
                boardTitle: 'Мой план',
                columnMode: 'personal_plan',
                entityType: 'sp.work_item',
            ),
            $ctx,
        );

        $unplannedColId = (string) $configured->columns[0]['column_id'];
        $weekColId = (string) $configured->columns[1]['column_id'];
        $board = $fixture['boards']->findById($boardId);
        self::assertNotNull($board);
        $cols = $fixture['columns']->listByBoard($boardId);

        // Unpositioned task resolves via COALESCE semantics to `is_default_unplanned = true`
        $resolver = new BoardColumnResolver();
        $resolvedCol = $resolver->resolveEffectiveColumn($board, $cols, null);
        self::assertSame($unplannedColId, $resolvedCol->id);

        // Moving on `personal_plan` emits 0 notifications; inserting a >64-byte rank auto-triggers window rebalance <= 5 bytes!
        $over64Prev = '0'.str_repeat('U', 65);
        $over64Next = '0'.str_repeat('U', 64).'V';
        $moved = $fixture['moveAction']->execute(
            new MoveBoardCardInput(
                boardId: $boardId,
                entityType: 'sp.work_item',
                entityId: '0194f3a0-9100-7000-8000-000000000001',
                targetColumnId: $weekColId,
                prevRankKey: $over64Prev,
                nextRankKey: $over64Next,
            ),
            $ctx,
        );

        self::assertSame(0, $moved->notificationsEmitted, 'personal_plan moves must emit 0 notifications.');
        self::assertTrue($moved->rebalanceScheduled, 'Rank > 64 bytes must schedule local window rebalance.');

        $afterRebalance = $fixture['positions']->findCardPosition($boardId, 'sp.work_item', '0194f3a0-9100-7000-8000-000000000001');
        self::assertNotNull($afterRebalance);
        self::assertLessThanOrEqual(5, strlen($afterRebalance->rankKey), 'Rebalanced rank keys must shrink back to <= 5 bytes.');
    }

    public function test_wip_hard_limit_and_causation_depth_over_8_rejected(): void
    {
        $fixture = $this->createInMemoryBoardsFixture();
        $ctx = $this->makeContext();
        $boardId = KernelUuidV7::generate();

        $configured = $fixture['configureAction']->execute(
            ConfigureBoardColumnsInput::fromColumns(
                boardId: $boardId,
                columns: [
                    [
                        'title' => 'In Progress',
                        'wip_limit_soft' => 1,
                        'wip_limit_hard' => 2,
                        'auto_mutations' => [['action' => 'assign_reviewer']],
                    ],
                    [
                        'title' => 'Done',
                        'is_terminal_done' => true,
                    ],
                ],
                boardTitle: 'Scrum Sprint Board',
                columnMode: 'board_custom',
                entityType: 'sp.work_item',
                projectId: '0194f3a0-8888-7000-8000-000000000088',
            ),
            $ctx,
        );

        $inProgressColId = (string) $configured->columns[0]['column_id'];
        $doneColId = (string) $configured->columns[1]['column_id'];

        // Card 1: count = 1 (within soft=1 and hard=2)
        $first = $fixture['moveAction']->execute(
            new MoveBoardCardInput(
                boardId: $boardId,
                entityType: 'sp.work_item',
                entityId: '0194f3a0-9200-7000-8000-000000000001',
                targetColumnId: $inProgressColId,
            ),
            $ctx,
        );
        self::assertFalse($first->wipSoftWarning);
        self::assertSame(1, $first->automationsTriggered);

        // Card 2: count = 2 -> exceeds wip_limit_soft (1) with warning, still within wip_limit_hard (2)
        $second = $fixture['moveAction']->execute(
            new MoveBoardCardInput(
                boardId: $boardId,
                entityType: 'sp.work_item',
                entityId: '0194f3a0-9200-7000-8000-000000000002',
                targetColumnId: $inProgressColId,
                prevRankKey: $first->rankKey,
            ),
            $ctx,
        );
        self::assertTrue($second->wipSoftWarning);

        // Card 3: count = 3 > wip_limit_hard (2) -> MUST throw DomainProblem('boards.wip_hard_limit_exceeded')!
        try {
            $ignored = $fixture['moveAction']->execute(
                new MoveBoardCardInput(
                    boardId: $boardId,
                    entityType: 'sp.work_item',
                    entityId: '0194f3a0-9200-7000-8000-000000000003',
                    targetColumnId: $inProgressColId,
                    prevRankKey: $second->rankKey,
                ),
                $ctx,
            );
            unset($ignored);
            self::fail('Expected exceeding wip_limit_hard to throw DomainProblem(boards.wip_hard_limit_exceeded).');
        } catch (DomainProblem $problem) {
            self::assertSame('boards.wip_hard_limit_exceeded', $problem->errorCode);
        }

        // Causation depth > 8 on Done column -> MUST throw DomainProblem('boards.causation_depth_exceeded')!
        try {
            $ignored = $fixture['moveAction']->execute(
                new MoveBoardCardInput(
                    boardId: $boardId,
                    entityType: 'sp.work_item',
                    entityId: '0194f3a0-9200-7000-8000-000000000001',
                    targetColumnId: $doneColId,
                    causationDepth: 9,
                ),
                $ctx,
            );
            unset($ignored);
            self::fail('Expected causation_depth > 8 to throw DomainProblem(boards.causation_depth_exceeded).');
        } catch (DomainProblem $problem) {
            self::assertSame('boards.causation_depth_exceeded', $problem->errorCode);
        }

        // PlanSprintAction + ListBoardsQuery + GetBoardCardsQuery (with FLS redaction) + 5 MCP tools check
        $sprintPlanned = $fixture['planSprintAction']->execute(
            new PlanSprintInput(
                boardId: $boardId,
                sprintId: '0194f3a0-9300-7000-8000-000000000001',
                targetColumnId: $doneColId,
                entityType: 'sp.work_item',
                entityIds: ['0194f3a0-9200-7000-8000-000000000010', '0194f3a0-9200-7000-8000-000000000011'],
            ),
            $ctx,
        );
        self::assertSame(2, $sprintPlanned->plannedCardsCount);

        $listed = $fixture['listBoardsQuery']->execute(new ListBoardsInput(), $ctx);
        self::assertCount(1, $listed->items);

        $cardsOut = $fixture['getCardsQuery']->execute(new GetBoardCardsInput($boardId), $ctx);
        self::assertTrue($cardsOut->columns[0]['redacted']);
        self::assertNull($cardsOut->columns[0]['sum_minor']);

        $allowPolicyQuery = new GetBoardCardsQuery(
            boards: $fixture['boards'],
            columns: $fixture['columns'],
            positions: $fixture['positions'],
            aggregates: $fixture['aggregates'],
            aggregatePolicy: new class implements BoardAggregatePolicyResolver {
                public function resolveAggregatePolicy(Board $board, OperationContext $ctx): array
                {
                    return ['canReadField' => true, 'preventAggInference' => true];
                }
            },
        );
        $allowedCardsOut = $allowPolicyQuery->execute(new GetBoardCardsInput($boardId), $ctx);
        self::assertFalse($allowedCardsOut->columns[0]['redacted']);
        self::assertSame(0, $allowedCardsOut->columns[0]['sum_minor']);

        if (function_exists('mb_convert_encoding') && class_exists(SdkManifestBridge::class)) {
            $bridge = new SdkManifestBridge();
            $specs = $bridge->bridgeManifests([new BoardsModuleManifest()], 'crm');
            $compiler = new ManifestCompiler();
            $compiled = $compiler->compile($specs, $bridge->makeCompilerConfig('crm', '/tmp/brd-c', '/tmp/brd-m.php'));
            self::assertSame(5, $compiled->mcpToolsCount);
            foreach ([
                'boards_list',
                'boards_get_cards',
                'boards_configure_columns',
                'boards_move_card',
                'boards_plan_sprint',
            ] as $toolName) {
                self::assertStringContainsString('"'.$toolName.'"', $compiled->mcpToolsJson);
            }
        }
    }

    public function test_move_automation_runs_only_after_commit_and_on_column_change_and_rejects_cross_board_column(): void
    {
        $fixture = $this->createInMemoryBoardsFixture();
        $ctx = $this->makeContext();
        $boardId = KernelUuidV7::generate();

        $configured = $fixture['configureAction']->execute(
            ConfigureBoardColumnsInput::fromColumns(
                boardId: $boardId,
                columns: [
                    ['title' => 'Todo'],
                    ['title' => 'Review', 'auto_mutations' => [['action' => 'notify_lead']]],
                ],
                boardTitle: 'Post-Commit Automation Board',
                columnMode: 'board_custom',
                entityType: 'sp.work_item',
                projectId: '0194f3a0-8888-7000-8000-000000000099',
            ),
            $ctx,
        );
        $reviewColId = (string) $configured->columns[1]['column_id'];

        $dispatched = [];
        $bridge = new BoardAutomationTriggerBridge(static function (array $payload) use (&$dispatched): void {
            $dispatched[] = $payload;
        });
        $failingPositions = new class implements BoardCardPositionRepository {
            public function findCardPosition(string $boardId, string $entityType, string $entityId): ?BoardCardPosition
            {
                return null;
            }

            public function listByBoard(string $boardId, ?string $columnId = null, ?string $sprintId = null, int $limit = 200): array
            {
                return [];
            }

            public function countByColumn(string $boardId, string $columnId): int
            {
                return 0;
            }

            public function upsertPosition(BoardCardPosition $position, ?callable $beforeUpsertInTx = null): BoardCardPosition
            {
                throw new DomainProblem(\FlexChassis\Kernel\Problem\ProblemCategory::Conflict, 'boards.simulated_tx_failure', 'Simulated DB failure.');
            }

            public function assignSprintBatch(string $boardId, string $companyId, string $columnId, string $sprintId, array $cards): int
            {
                return 0;
            }

            public function rebalanceColumnWindowSkipLocked(string $boardId, string $columnId, int $windowSize, callable $rebalanceCallback, ?string $aroundRankKey = null): array
            {
                return ['rebalancedCount' => 0, 'maxKeyLengthAfter' => 0];
            }
        };
        $failingMove = new MoveBoardCardAction(
            boards: $fixture['boards'],
            columns: $fixture['columns'],
            positions: $failingPositions,
            stageCoordinator: new StageBackedMoveCoordinator(
                new class implements StageTransitionGateway {
                    public function transitionStage(string $entityType, string $entityId, ?string $fromStageId, string $toStageId, OperationContext $ctx): void {}
                },
                $failingPositions,
            ),
            automationBridge: $bridge,
        );

        try {
            $ignored = $failingMove->execute(
                new MoveBoardCardInput(
                    boardId: $boardId,
                    entityType: 'sp.work_item',
                    entityId: '0194f3a0-9200-7000-8000-000000000021',
                    targetColumnId: $reviewColId,
                ),
                $ctx,
            );
            unset($ignored);
            self::fail('Expected simulated DB failure.');
        } catch (DomainProblem $problem) {
            self::assertSame('boards.simulated_tx_failure', $problem->errorCode);
        }
        self::assertCount(0, $dispatched, 'Automations MUST NOT fire when move persistence fails.');

        $trackingMove = new MoveBoardCardAction(
            boards: $fixture['boards'],
            columns: $fixture['columns'],
            positions: $fixture['positions'],
            stageCoordinator: new StageBackedMoveCoordinator(
                new class implements StageTransitionGateway {
                    public function transitionStage(string $entityType, string $entityId, ?string $fromStageId, string $toStageId, OperationContext $ctx): void {}
                },
                $fixture['positions'],
            ),
            automationBridge: $bridge,
        );
        $entered = $trackingMove->execute(
            new MoveBoardCardInput(
                boardId: $boardId,
                entityType: 'sp.work_item',
                entityId: '0194f3a0-9200-7000-8000-000000000022',
                targetColumnId: $reviewColId,
            ),
            $ctx,
        );
        self::assertSame(1, $entered->automationsTriggered);
        self::assertCount(1, $dispatched);

        // Same-column reorder MUST NOT re-trigger column-entry automations
        $reordered = $trackingMove->execute(
            new MoveBoardCardInput(
                boardId: $boardId,
                entityType: 'sp.work_item',
                entityId: '0194f3a0-9200-7000-8000-000000000022',
                targetColumnId: $reviewColId,
                prevRankKey: $entered->rankKey,
            ),
            $ctx,
        );
        self::assertSame(0, $reordered->automationsTriggered);
        self::assertCount(1, $dispatched);

        // Cross-board column overwrite MUST be rejected by PgBoardColumnRepository
        $sqlLog = [];
        $pgColRepo = new PgBoardColumnRepository($this->createSqlRecordingConnection($sqlLog));
        $otherBoardId = KernelUuidV7::generate();
        try {
            $pgColRepo->saveBoardColumns($otherBoardId, [
                new BoardColumn(
                    id: $reviewColId,
                    boardId: $boardId,
                    companyId: self::COMPANY_ID,
                    title: 'Hijacked',
                    rankKey: 'U',
                ),
            ]);
            self::fail('Expected cross-board column save to throw boards.column_board_mismatch.');
        } catch (DomainProblem $problem) {
            self::assertSame('boards.column_board_mismatch', $problem->errorCode);
        }
    }

    public function test_rebalance_window_never_crashes_on_colliding_rank_key_tie_groups(): void
    {
        $boardId = KernelUuidV7::generate();
        $columnId = KernelUuidV7::generate();
        $e1 = '0194f3a0-9200-7000-8000-000000000001';
        $e2 = '0194f3a0-9200-7000-8000-000000000002';
        $e3 = '0194f3a0-9200-7000-8000-000000000003';

        $updatedRanks = [];
        $makeConn = function (bool $lockAllThree) use ($boardId, $columnId, $e1, $e2, $e3, &$updatedRanks): ConnectionInterface {
            return new class($boardId, $columnId, self::COMPANY_ID, $e1, $e2, $e3, $lockAllThree, $updatedRanks) implements ConnectionInterface {
                /** @param list<string> $ranksRef */
                public function __construct(
                    private readonly string $boardId,
                    private readonly string $columnId,
                    private readonly string $companyId,
                    private readonly string $e1,
                    private readonly string $e2,
                    private readonly string $e3,
                    private readonly bool $lockAllThree,
                    private array &$ranksRef,
                ) {}

                public function table($table, $as = null)
                {
                    throw new \RuntimeException('Unused');
                }

                public function raw($value)
                {
                    return $value;
                }

                public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
                {
                    $sql = (string) $query;
                    if (str_contains($sql, 'COUNT(*)::integer AS cnt')) {
                        return (object) ['cnt' => 3];
                    }

                    return null;
                }

                public function scalar($query, $bindings = [], $useReadPdo = true): mixed
                {
                    return null;
                }

                public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
                {
                    $sql = (string) $query;
                    if (str_contains($sql, 'FOR UPDATE SKIP LOCKED')) {
                        $rows = [
                            (object) ['board_id' => $this->boardId, 'entity_type' => 'sp.work_item', 'entity_id' => $this->e1, 'company_id' => $this->companyId, 'column_id' => $this->columnId, 'rank_key' => 'U'],
                            (object) ['board_id' => $this->boardId, 'entity_type' => 'sp.work_item', 'entity_id' => $this->e2, 'company_id' => $this->companyId, 'column_id' => $this->columnId, 'rank_key' => 'U'],
                        ];
                        if ($this->lockAllThree) {
                            $rows[] = (object) ['board_id' => $this->boardId, 'entity_type' => 'sp.work_item', 'entity_id' => $this->e3, 'company_id' => $this->companyId, 'column_id' => $this->columnId, 'rank_key' => 'U'];
                        }

                        return $rows;
                    }
                    if (str_contains($sql, 'SELECT entity_type, entity_id')) {
                        $span = [
                            (object) ['entity_type' => 'sp.work_item', 'entity_id' => $this->e1],
                            (object) ['entity_type' => 'sp.work_item', 'entity_id' => $this->e2],
                        ];
                        if ($this->lockAllThree) {
                            $span[] = (object) ['entity_type' => 'sp.work_item', 'entity_id' => $this->e3];
                        }

                        return $span;
                    }

                    return [];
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
                    if (isset($bindings[0]) && is_string($bindings[0])) {
                        $this->ranksRef[] = $bindings[0];
                    }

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
        };

        $allocator = new FractionalRankAllocator();
        $rebalanceCb = static function (array $locked, ?string $lowerExclusive, ?string $upperExclusive) use ($allocator): array {
            return $allocator->rebalanceKeys(count($locked), $lowerExclusive, $upperExclusive);
        };

        // 1. Partial tie-group lock returns rebalancedCount = 0 instead of crashing on invalid_rank_bounds
        $partialRepo = new PgBoardCardPositionRepository($makeConn(false));
        $partialRes = $partialRepo->rebalanceColumnWindowSkipLocked($boardId, $columnId, 2, $rebalanceCb);
        self::assertSame(['rebalancedCount' => 0, 'maxKeyLengthAfter' => 0], $partialRes);
        self::assertCount(0, $updatedRanks);

        // 2. Full tie-group lock rebalances all 3 colliding cards into strictly increasing keys
        $fullRepo = new PgBoardCardPositionRepository($makeConn(true));
        $fullRes = $fullRepo->rebalanceColumnWindowSkipLocked($boardId, $columnId, 10, $rebalanceCb);
        self::assertSame(3, $fullRes['rebalancedCount']);
        self::assertCount(3, $updatedRanks);
        self::assertTrue(strcmp($updatedRanks[0], $updatedRanks[1]) < 0 && strcmp($updatedRanks[1], $updatedRanks[2]) < 0);
    }

    private function makeContext(): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: null,
            orgScopeLtree: 'hq.product',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString(KernelUuidV7::generate()),
            idempotencyKey: 'idem-'.bin2hex(random_bytes(6)),
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }

    /**
     * @return array{
     *     boards: BoardRepository,
     *     columns: BoardColumnRepository,
     *     positions: BoardCardPositionRepository,
     *     aggregates: ColumnAggregateCalculator,
     *     configureAction: ConfigureBoardColumnsAction,
     *     moveAction: MoveBoardCardAction,
     *     planSprintAction: PlanSprintAction,
     *     listBoardsQuery: ListBoardsQuery,
     *     getCardsQuery: GetBoardCardsQuery
     * }
     */
    private function createInMemoryBoardsFixture(): array
    {
        /** @var array<string, Board> $boardsMap */
        $boardsMap = [];
        /** @var array<string, array<string, BoardColumn>> $colsMap */
        $colsMap = [];
        /** @var array<string, array<string, BoardCardPosition>> $posMap */
        $posMap = [];

        $boardsRepo = new class($boardsMap) implements BoardRepository {
            /** @param array<string, Board> $map */
            public function __construct(private array &$map) {}

            public function save(Board $board, ?int $expectedVersion = null): Board
            {
                $this->map[$board->id] = $board;

                return $board;
            }

            public function findById(string $boardId): ?Board
            {
                return $this->map[$boardId] ?? null;
            }

            public function listVisible(?string $projectId = null, ?string $entityType = null, ?string $columnMode = null, int $limit = 50): array
            {
                return array_slice(array_values($this->map), 0, $limit);
            }
        };

        $colsRepo = new class($colsMap) implements BoardColumnRepository {
            /** @param array<string, array<string, BoardColumn>> $map */
            public function __construct(private array &$map) {}

            public function listByBoard(string $boardId): array
            {
                $cols = array_values($this->map[$boardId] ?? []);
                usort($cols, static fn (BoardColumn $a, BoardColumn $b): int => [$a->rankKey, $a->id] <=> [$b->rankKey, $b->id]);

                return $cols;
            }

            public function findById(string $boardId, string $columnId): ?BoardColumn
            {
                return $this->map[$boardId][$columnId] ?? null;
            }

            public function saveBoardColumns(string $boardId, array $columns): array
            {
                foreach ($columns as $c) {
                    $this->map[$boardId][$c->id] = $c;
                }

                return $this->listByBoard($boardId);
            }
        };

        $posRepo = new class($posMap) implements BoardCardPositionRepository {
            /** @param array<string, array<string, BoardCardPosition>> $map */
            public function __construct(private array &$map) {}

            public function findCardPosition(string $boardId, string $entityType, string $entityId): ?BoardCardPosition
            {
                return $this->map[$boardId][$entityType.':'.$entityId] ?? null;
            }

            public function listByBoard(string $boardId, ?string $columnId = null, ?string $sprintId = null, int $limit = 200): array
            {
                $list = [];
                foreach ($this->map[$boardId] ?? [] as $p) {
                    if ($columnId !== null && $p->columnId !== $columnId) {
                        continue;
                    }
                    if ($sprintId !== null && $p->sprintId !== $sprintId) {
                        continue;
                    }
                    $list[] = $p;
                }
                usort($list, static fn (BoardCardPosition $a, BoardCardPosition $b): int => [$a->columnId, $a->rankKey, $a->entityId] <=> [$b->columnId, $b->rankKey, $b->entityId]);

                return array_slice($list, 0, $limit);
            }

            public function countByColumn(string $boardId, string $columnId): int
            {
                return count($this->listByBoard($boardId, $columnId));
            }

            public function upsertPosition(BoardCardPosition $position, ?callable $beforeUpsertInTx = null): BoardCardPosition
            {
                if ($beforeUpsertInTx !== null) {
                    $beforeUpsertInTx();
                }
                $this->map[$position->boardId][$position->entityType.':'.$position->entityId] = $position;

                return $position;
            }

            public function assignSprintBatch(string $boardId, string $companyId, string $columnId, string $sprintId, array $cards): int
            {
                foreach ($cards as $c) {
                    $this->upsertPosition(new BoardCardPosition(
                        boardId: $boardId,
                        entityType: $c['entityType'],
                        entityId: $c['entityId'],
                        companyId: $companyId,
                        columnId: $columnId,
                        rankKey: $c['rankKey'],
                        sprintId: $sprintId,
                    ));
                }

                return count($cards);
            }

            public function rebalanceColumnWindowSkipLocked(string $boardId, string $columnId, int $windowSize, callable $rebalanceCallback, ?string $aroundRankKey = null): array
            {
                $window = $this->listByBoard($boardId, $columnId, null, $windowSize);
                if ($window === []) {
                    return ['rebalancedCount' => 0, 'maxKeyLengthAfter' => 0];
                }
                $newKeys = $rebalanceCallback($window, null, null);
                $maxLen = 0;
                foreach ($window as $i => $p) {
                    $maxLen = max($maxLen, strlen($newKeys[$i]));
                    $this->upsertPosition(new BoardCardPosition(
                        boardId: $p->boardId,
                        entityType: $p->entityType,
                        entityId: $p->entityId,
                        companyId: $p->companyId,
                        columnId: $p->columnId,
                        rankKey: $newKeys[$i],
                        sprintId: $p->sprintId,
                    ));
                }

                return ['rebalancedCount' => count($window), 'maxKeyLengthAfter' => $maxLen];
            }
        };

        $stageGateway = new class implements StageTransitionGateway {
            public function transitionStage(string $entityType, string $entityId, ?string $fromStageId, string $toStageId, OperationContext $ctx): void {}
        };

        $aggregates = new class($posRepo) implements ColumnAggregateCalculator {
            public function __construct(private readonly BoardCardPositionRepository $posRepo) {}

            public function calculateByColumn(string $boardId, array $cardRows = []): array
            {
                $out = [];
                foreach ($this->posRepo->listByBoard($boardId) as $p) {
                    $out[$p->columnId] ??= ['visible_sum_minor' => 0, 'masked_rows_count' => 0, 'total_rows_count' => 0];
                    ++$out[$p->columnId]['total_rows_count'];
                }

                return $out;
            }
        };

        $allocator = new FractionalRankAllocator();
        $rebalanceAction = new RebalanceColumnWindowAction($posRepo, $allocator);
        $stageCoord = new StageBackedMoveCoordinator($stageGateway, $posRepo);
        $autoBridge = new BoardAutomationTriggerBridge();

        return [
            'boards' => $boardsRepo,
            'columns' => $colsRepo,
            'positions' => $posRepo,
            'aggregates' => $aggregates,
            'configureAction' => new ConfigureBoardColumnsAction($boardsRepo, $colsRepo, $allocator),
            'moveAction' => new MoveBoardCardAction($boardsRepo, $colsRepo, $posRepo, $stageCoord, $autoBridge, $allocator, new BoardColumnResolver(), $rebalanceAction),
            'planSprintAction' => new PlanSprintAction($boardsRepo, $colsRepo, $posRepo, $allocator),
            'listBoardsQuery' => new ListBoardsQuery($boardsRepo),
            'getCardsQuery' => new GetBoardCardsQuery($boardsRepo, $colsRepo, $posRepo, $aggregates),
        ];
    }

    /**
     * @param list<string> $emittedSql
     */
    private function createSqlRecordingConnection(array &$emittedSql): ConnectionInterface
    {
        return new class($emittedSql) implements ConnectionInterface {
            /** @param list<string> $sqlRef */
            public function __construct(private array &$sqlRef) {}

            public function table($table, $as = null)
            {
                throw new \RuntimeException('Unused');
            }

            public function raw($value)
            {
                return $value;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $this->sqlRef[] = (string) $query;

                return null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                $this->sqlRef[] = (string) $query;

                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $this->sqlRef[] = (string) $query;

                return [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                yield from [];
            }

            public function insert($query, $bindings = []): bool
            {
                $this->sqlRef[] = (string) $query;

                return true;
            }

            public function update($query, $bindings = []): int
            {
                $this->sqlRef[] = (string) $query;

                return 1;
            }

            public function delete($query, $bindings = []): int
            {
                $this->sqlRef[] = (string) $query;

                return 1;
            }

            public function statement($query, $bindings = []): bool
            {
                $this->sqlRef[] = (string) $query;

                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                $this->sqlRef[] = (string) $query;

                return 1;
            }

            public function unprepared($query): bool
            {
                $this->sqlRef[] = (string) $query;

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

    /**
     * @return ?array{0: PDO, 1: PDO}
     */
    private function tryConnectLivePg19(): ?array
    {
        $dsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (! is_string($dsn) || trim($dsn) === '') {
            return null;
        }
        $rawAdminUser = getenv('FLEXCRM_TEST_PG_ADMIN_USER');
        $adminUser = ($rawAdminUser !== false && $rawAdminUser !== '') ? $rawAdminUser : 'postgres';
        $rawAdminPass = getenv('FLEXCRM_TEST_PG_ADMIN_PASSWORD');
        $adminPass = $rawAdminPass !== false ? $rawAdminPass : '';
        $rawRuntimeUser = getenv('FLEXCRM_TEST_PG_RUNTIME_USER');
        $runtimeUser = ($rawRuntimeUser !== false && $rawRuntimeUser !== '') ? $rawRuntimeUser : 'crm_core_runtime';
        $rawRuntimePass = getenv('FLEXCRM_TEST_PG_RUNTIME_PASSWORD');
        $runtimePass = $rawRuntimePass !== false ? $rawRuntimePass : '';

        try {
            $admin = new PDO($dsn, $adminUser, $adminPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $runtime = new PDO($dsn, $runtimeUser, $runtimePass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

            return [$admin, $runtime];
        } catch (PDOException) {
            return null;
        }
    }

    private function applyPgGucs(PDO $pdo, string $accountId, string $companyId, string $actorId): void
    {
        $stmt = $pdo->prepare(
            "SELECT
                pg_catalog.set_config('flexcrm.account_id', ?, true),
                pg_catalog.set_config('flexcrm.active_company_id', ?, true),
                pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                pg_catalog.set_config('flexcrm.actor_user_id', ?, true)",
        );
        $stmt->execute([$accountId, $companyId, $companyId, $actorId]);
    }

    private function wrapPdo(PDO $pdo): ConnectionInterface
    {
        return new class($pdo) implements ConnectionInterface {
            public function __construct(private readonly PDO $pdo) {}

            public function table($table, $as = null)
            {
                throw new \RuntimeException('Unused');
            }

            public function raw($value)
            {
                return $value;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $rows = $this->select($query, $bindings, $useReadPdo);

                return $rows[0] ?? null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                $stmt = $this->pdo->prepare((string) $query);
                $stmt->execute($this->prepareBindings($bindings));

                return $stmt->fetchColumn();
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $stmt = $this->pdo->prepare((string) $query);
                $stmt->execute($this->prepareBindings($bindings));

                return $stmt->fetchAll(PDO::FETCH_OBJ);
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                foreach ($this->select($query, $bindings, $useReadPdo) as $row) {
                    yield $row;
                }
            }

            public function insert($query, $bindings = []): bool
            {
                return $this->statement($query, $bindings);
            }

            public function update($query, $bindings = []): int
            {
                return $this->affectingStatement($query, $bindings);
            }

            public function delete($query, $bindings = []): int
            {
                return $this->affectingStatement($query, $bindings);
            }

            public function statement($query, $bindings = []): bool
            {
                $stmt = $this->pdo->prepare((string) $query);

                return $stmt->execute($this->prepareBindings($bindings));
            }

            public function affectingStatement($query, $bindings = []): int
            {
                $stmt = $this->pdo->prepare((string) $query);
                $stmt->execute($this->prepareBindings($bindings));

                return $stmt->rowCount();
            }

            public function unprepared($query): bool
            {
                $this->pdo->exec((string) $query);

                return true;
            }

            public function prepareBindings(array $bindings): array
            {
                return array_map(static fn (mixed $v): mixed => is_bool($v) ? ($v ? 'true' : 'false') : $v, $bindings);
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                $own = ! $this->pdo->inTransaction();
                if ($own) {
                    $this->pdo->beginTransaction();
                }
                try {
                    $res = $callback($this);
                    if ($own && $this->pdo->inTransaction()) {
                        $this->pdo->commit();
                    }

                    return $res;
                } catch (\Throwable $e) {
                    if ($own && $this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                    throw $e;
                }
            }

            public function beginTransaction(): void
            {
                $this->pdo->beginTransaction();
            }

            public function commit(): void
            {
                $this->pdo->commit();
            }

            public function rollBack($toLevel = null): void
            {
                $this->pdo->rollBack();
            }

            public function transactionLevel(): int
            {
                return $this->pdo->inTransaction() ? 1 : 0;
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
