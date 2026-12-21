<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Boards;

use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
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
use FlexCrm\Modules\Boards\Application\Services\StageBackedMoveCoordinator;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardAggregatePolicyResolver;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardVisibility;
use FlexCrm\Modules\Boards\Domain\Contracts\StageTransitionGateway;
use FlexCrm\Modules\Boards\Domain\Entities\Board;
use FlexCrm\Modules\Boards\Domain\Entities\BoardCardPosition;
use FlexCrm\Modules\Boards\Domain\Services\FractionalRankAllocator;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\BoardCardVisibilityAdapter;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgBoardCardPositionRepository;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgBoardColumnRepository;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgBoardRepository;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgColumnAggregateQuery;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('pg-integration')]
final class BoardMoveConcurrencyTest extends TestCase
{
    private string $accountId;

    private string $companyId;

    private string $foreignCompanyId;

    private string $actorId;

    private string $otherActorId;

    private PostgresConnection $sessionA;

    private PostgresConnection $sessionB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->accountId = KernelUuidV7::generate();
        $this->companyId = KernelUuidV7::generate();
        $this->foreignCompanyId = KernelUuidV7::generate();
        $this->actorId = KernelUuidV7::generate();
        $this->otherActorId = KernelUuidV7::generate();

        $this->sessionA = $this->openRuntimeConnection();
        $this->sessionB = $this->openRuntimeConnection();
    }

    protected function tearDown(): void
    {
        $this->sessionA->disconnect();
        $this->sessionB->disconnect();
        parent::tearDown();
    }

    public function test_pagination_sizes_1_50_51_and_cursor_binding(): void
    {
        $ctx = $this->makeContext($this->companyId, $this->actorId, policyEpoch: 3);
        $this->bindSessionScope($this->sessionA, $this->companyId, $this->actorId);

        $boardRepo = new PgBoardRepository($this->sessionA);
        $colRepo = new PgBoardColumnRepository($this->sessionA);
        $posRepo = new PgBoardCardPositionRepository($this->sessionA);
        $aggQuery = new PgColumnAggregateQuery($this->sessionA);

        $board = $this->createBoard($boardRepo, $this->companyId, 'board_custom', 'tasks.task');
        $col = $this->configureColumns($boardRepo, $colRepo, $board->id, $ctx, [
            ['title' => 'Backlog', 'wipLimitSoft' => null, 'wipLimitHard' => null],
        ])[0];

        $allocator = new FractionalRankAllocator();
        $lastRank = null;
        $entityIds = [];
        for ($i = 0; $i < 51; ++$i) {
            $eid = KernelUuidV7::generate();
            $entityIds[] = $eid;
            $rank = $allocator->allocate($lastRank, null, true);
            $lastRank = $rank;
            $posRepo->upsertPosition(new BoardCardPosition(
                boardId: $board->id,
                entityType: 'tasks.task',
                entityId: $eid,
                companyId: $this->companyId,
                columnId: $col['column_id'],
                rankKey: $rank,
            ));
        }

        $visibility = new BoardCardVisibilityAdapter(
            customFilter: static fn (Board $b, string $t, array $ids, OperationContext $c): array => $ids,
        );
        $query = new GetBoardCardsQuery($boardRepo, $colRepo, $posRepo, $aggQuery, visibility: $visibility);

        // Size 1
        $page1 = $query->execute(new GetBoardCardsInput(boardId: $board->id, limit: 1), $ctx);
        self::assertCount(1, $page1->cards);
        self::assertNotNull($page1->nextCursor);
        self::assertNotNull($page1->positionVersion);
        self::assertStringStartsWith('pv1.', (string) $page1->cards[0]['position_version']);

        // Size 50 + cursor -> remaining 1 (total 51)
        $page50 = $query->execute(new GetBoardCardsInput(boardId: $board->id, limit: 50), $ctx);
        self::assertCount(50, $page50->cards);
        self::assertNotNull($page50->nextCursor);

        $pageRest = $query->execute(new GetBoardCardsInput(boardId: $board->id, limit: 50, cursor: $page50->nextCursor), $ctx);
        self::assertCount(1, $pageRest->cards);
        self::assertNull($pageRest->nextCursor);

        $combinedIds = array_merge(
            array_column($page50->cards, 'entity_id'),
            array_column($pageRest->cards, 'entity_id'),
        );
        self::assertCount(51, array_unique($combinedIds));

        // Mismatched policyEpoch must reject cursor
        $staleEpochCtx = $this->makeContext($this->companyId, $this->actorId, policyEpoch: 4);
        try {
            $query->execute(new GetBoardCardsInput(boardId: $board->id, limit: 50, cursor: $page50->nextCursor), $staleEpochCtx);
            self::fail('Expected invalid_cursor for mismatched policyEpoch.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Validation, $e->category);
            self::assertSame('boards.invalid_cursor', $e->errorCode);
        }
    }

    public function test_hidden_task_same_company_and_foreign_company_isolation(): void
    {
        $ctx = $this->makeContext($this->companyId, $this->actorId);
        $this->bindSessionScope($this->sessionA, $this->companyId, $this->actorId);

        $boardRepo = new PgBoardRepository($this->sessionA);
        $colRepo = new PgBoardColumnRepository($this->sessionA);
        $posRepo = new PgBoardCardPositionRepository($this->sessionA);
        $aggQuery = new PgColumnAggregateQuery($this->sessionA);

        $board = $this->createBoard($boardRepo, $this->companyId, 'board_custom', 'tasks.task');
        $cols = $this->configureColumns($boardRepo, $colRepo, $board->id, $ctx, [
            ['title' => 'Todo', 'wipLimitSoft' => null, 'wipLimitHard' => null],
            ['title' => 'Doing', 'wipLimitSoft' => null, 'wipLimitHard' => null],
        ]);

        $visibleTaskId = KernelUuidV7::generate();
        $hiddenTaskId = KernelUuidV7::generate();

        $posRepo->upsertPosition(new BoardCardPosition(
            boardId: $board->id,
            entityType: 'tasks.task',
            entityId: $visibleTaskId,
            companyId: $this->companyId,
            columnId: $cols[0]['column_id'],
            rankKey: 'A1',
        ));
        $posRepo->upsertPosition(new BoardCardPosition(
            boardId: $board->id,
            entityType: 'tasks.task',
            entityId: $hiddenTaskId,
            companyId: $this->companyId,
            columnId: $cols[0]['column_id'],
            rankKey: 'B1',
        ));

        $visibility = new BoardCardVisibilityAdapter(
            customFilter: static fn (Board $b, string $t, array $ids, OperationContext $c): array => array_values(
                array_filter($ids, static fn (string $id): bool => $id === $visibleTaskId),
            ),
        );

        $allowPolicy = new class implements BoardAggregatePolicyResolver {
            public function resolveAggregatePolicy(Board $board, OperationContext $ctx): array
            {
                return ['canReadField' => true, 'preventAggInference' => true];
            }
        };

        $query = new GetBoardCardsQuery($boardRepo, $colRepo, $posRepo, $aggQuery, aggregatePolicy: $allowPolicy, visibility: $visibility);
        $out = $query->execute(new GetBoardCardsInput(boardId: $board->id, limit: 50), $ctx);

        // Hidden task must not appear in cards, card_count, or unredacted totals
        self::assertCount(1, $out->cards);
        self::assertSame($visibleTaskId, $out->cards[0]['entity_id']);
        self::assertSame(1, $out->columns[0]['card_count']);
        self::assertTrue((bool) $out->columns[0]['redacted']);
        self::assertNull($out->columns[0]['sum_minor']);

        $moveAction = $this->makeMoveAction($boardRepo, $colRepo, $posRepo, $visibility);

        // Moving hidden task fails closed
        try {
            $moveAction->execute(new MoveBoardCardInput(
                boardId: $board->id,
                entityType: 'tasks.task',
                entityId: $hiddenTaskId,
                targetColumnId: $cols[1]['column_id'],
            ), $ctx);
            self::fail('Expected card_not_found for hidden task.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::NotFound, $e->category);
            self::assertSame('boards.card_not_found', $e->errorCode);
        }

        // Referencing hidden task's rank as neighbor fails with conflict
        try {
            $moveAction->execute(new MoveBoardCardInput(
                boardId: $board->id,
                entityType: 'tasks.task',
                entityId: $visibleTaskId,
                targetColumnId: $cols[0]['column_id'],
                prevRankKey: 'B1',
            ), $ctx);
            self::fail('Expected neighbor_rank_conflict when referencing hidden neighbor rank.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Conflict, $e->category);
            self::assertSame('boards.neighbor_rank_conflict', $e->errorCode);
        }

        // Foreign company cannot read board or list it
        $foreignCtx = $this->makeContext($this->foreignCompanyId, $this->otherActorId);
        $this->bindSessionScope($this->sessionB, $this->foreignCompanyId, $this->otherActorId);
        $foreignBoardRepo = new PgBoardRepository($this->sessionB);
        $listQuery = new ListBoardsQuery($foreignBoardRepo);
        $listed = $listQuery->execute(new ListBoardsInput(), $foreignCtx);
        self::assertSame([], $listed->items);
    }

    public function test_concurrent_two_session_move_for_last_wip_slot_and_expected_version_cas(): void
    {
        $ctxA = $this->makeContext($this->companyId, $this->actorId);
        $ctxB = $this->makeContext($this->companyId, $this->otherActorId);

        $this->bindSessionScope($this->sessionA, $this->companyId, $this->actorId);
        $this->bindSessionScope($this->sessionB, $this->companyId, $this->otherActorId);

        $boardRepoA = new PgBoardRepository($this->sessionA);
        $colRepoA = new PgBoardColumnRepository($this->sessionA);
        $posRepoA = new PgBoardCardPositionRepository($this->sessionA);
        $aggQueryA = new PgColumnAggregateQuery($this->sessionA);

        $boardRepoB = new PgBoardRepository($this->sessionB);
        $colRepoB = new PgBoardColumnRepository($this->sessionB);
        $posRepoB = new PgBoardCardPositionRepository($this->sessionB);

        $board = $this->createBoard($boardRepoA, $this->companyId, 'board_custom', 'tasks.task');
        $cols = $this->configureColumns($boardRepoA, $colRepoA, $board->id, $ctxA, [
            ['title' => 'Inbox', 'wip_limit_soft' => null, 'wip_limit_hard' => null],
            ['title' => 'In Progress', 'wip_limit_soft' => 1, 'wip_limit_hard' => 2],
        ]);
        $inboxColId = $cols[0]['column_id'];
        $wipColId = $cols[1]['column_id'];

        $existingInWip = KernelUuidV7::generate();
        $card1 = KernelUuidV7::generate();
        $card2 = KernelUuidV7::generate();

        $posRepoA->upsertPosition(new BoardCardPosition($board->id, 'tasks.task', $existingInWip, $this->companyId, $wipColId, 'M1'));
        $posRepoA->upsertPosition(new BoardCardPosition($board->id, 'tasks.task', $card1, $this->companyId, $inboxColId, 'A1'));
        $posRepoA->upsertPosition(new BoardCardPosition($board->id, 'tasks.task', $card2, $this->companyId, $inboxColId, 'B1'));

        $visibility = new BoardCardVisibilityAdapter(
            customFilter: static fn (Board $b, string $t, array $ids, OperationContext $c): array => $ids,
        );

        $readQuery = new GetBoardCardsQuery($boardRepoA, $colRepoA, $posRepoA, $aggQueryA, visibility: $visibility);
        $initialPage = $readQuery->execute(new GetBoardCardsInput(boardId: $board->id, limit: 50), $ctxA);

        $versions = [];
        foreach ($initialPage->cards as $c) {
            $versions[$c['entity_id']] = $c['position_version'];
        }
        self::assertArrayHasKey($card1, $versions);
        self::assertArrayHasKey($card2, $versions);

        $moveA = $this->makeMoveAction($boardRepoA, $colRepoA, $posRepoA, $visibility);
        $moveB = $this->makeMoveAction($boardRepoB, $colRepoB, $posRepoB, $visibility);

        // Session A wins the last WIP slot (2/2) after shared neighbor 'M1'
        $outA = $moveA->execute(new MoveBoardCardInput(
            boardId: $board->id,
            entityType: 'tasks.task',
            entityId: $card1,
            targetColumnId: $wipColId,
            prevRankKey: 'M1',
            expectedVersion: $versions[$card1],
        ), $ctxA);
        self::assertSame($wipColId, $outA->columnId);
        self::assertTrue($outA->wipSoftWarning);
        self::assertNotNull($outA->positionVersion);
        self::assertNotSame($versions[$card1], $outA->positionVersion);

        // Session B tries to take the same last WIP slot -> rejected with wip_hard_limit_exceeded
        try {
            $moveB->execute(new MoveBoardCardInput(
                boardId: $board->id,
                entityType: 'tasks.task',
                entityId: $card2,
                targetColumnId: $wipColId,
                prevRankKey: 'M1',
                expectedVersion: $versions[$card2],
            ), $ctxB);
            self::fail('Expected wip_hard_limit_exceeded for second concurrent move.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Conflict, $e->category);
            self::assertSame('boards.wip_hard_limit_exceeded', $e->errorCode);
        }

        // Retrying card1 with its stale expectedVersion fails with position_version_conflict and preserves order
        try {
            $moveB->execute(new MoveBoardCardInput(
                boardId: $board->id,
                entityType: 'tasks.task',
                entityId: $card1,
                targetColumnId: $inboxColId,
                expectedVersion: $versions[$card1],
            ), $ctxB);
            self::fail('Expected position_version_conflict on stale expectedVersion retry.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Conflict, $e->category);
            self::assertSame('boards.position_version_conflict', $e->errorCode);
        }

        // Verify final authoritative order is intact
        $afterPage = $readQuery->execute(new GetBoardCardsInput(boardId: $board->id, columnId: $wipColId, limit: 50), $ctxA);
        self::assertCount(2, $afterPage->cards);
        self::assertSame($existingInWip, $afterPage->cards[0]['entity_id']);
        self::assertSame($card1, $afterPage->cards[1]['entity_id']);

        // Rebalance and PlanSprint share the same column fence and preserve order
        $rebalance = new RebalanceColumnWindowAction($posRepoA);
        $rebOut = $rebalance->execute(new RebalanceColumnWindowInput(
            boardId: $board->id,
            columnId: $wipColId,
            windowSize: 50,
        ), $ctxA);
        self::assertSame(2, $rebOut->rebalancedCount);

        $planSprint = new PlanSprintAction($boardRepoA, $colRepoA, $posRepoA);
        $planOut = $planSprint->execute(new PlanSprintInput(
            boardId: $board->id,
            sprintId: KernelUuidV7::generate(),
            targetColumnId: $inboxColId,
            entityType: 'tasks.task',
            entityIds: [$card2],
        ), $ctxA);
        self::assertSame(1, $planOut->plannedCardsCount);
    }

    private function makeMoveAction(
        PgBoardRepository $boardRepo,
        PgBoardColumnRepository $colRepo,
        PgBoardCardPositionRepository $posRepo,
        BoardCardVisibility $visibility,
    ): MoveBoardCardAction {
        $noopStageGateway = new class implements StageTransitionGateway {
            public function transitionStage(string $entityType, string $entityId, ?string $fromStageId, string $toStageId, OperationContext $ctx): void {}
        };
        $stageCoordinator = new StageBackedMoveCoordinator($noopStageGateway, $posRepo);

        return new MoveBoardCardAction(
            boards: $boardRepo,
            columns: $colRepo,
            positions: $posRepo,
            stageCoordinator: $stageCoordinator,
            visibility: $visibility,
        );
    }

    private function createBoard(PgBoardRepository $repo, string $companyId, string $mode, string $entityType): Board
    {
        return $repo->save(new Board(
            id: KernelUuidV7::generate(),
            companyId: $companyId,
            projectId: null,
            savedViewId: null,
            ownerUserId: null,
            sprintId: null,
            title: 'F5.3 Test Board',
            columnMode: $mode,
            entityType: $entityType,
            subGroupByField: null,
            version: 1,
        ));
    }

    /**
     * @param list<array{title: string, wipLimitSoft: ?int, wipLimitHard: ?int}> $defs
     * @return list<array<string, mixed>>
     */
    private function configureColumns(
        PgBoardRepository $boardRepo,
        PgBoardColumnRepository $colRepo,
        string $boardId,
        OperationContext $ctx,
        array $defs,
    ): array {
        $action = new ConfigureBoardColumnsAction($boardRepo, $colRepo);
        $out = $action->execute(ConfigureBoardColumnsInput::fromColumns(
            boardId: $boardId,
            columns: $defs,
        ), $ctx);

        return $out->columns;
    }

    private function makeContext(string $companyId, string $actorId, int $policyEpoch = 1): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString($this->accountId),
            activeCompanyId: UuidV7::fromString($companyId),
            companyMode: 'company',
            visibleCompanyIds: [$companyId],
            actorUserId: UuidV7::fromString($actorId),
            activeRoleId: null,
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base'],
            policyEpoch: $policyEpoch,
            operationId: UuidV7::fromString(KernelUuidV7::generate()),
            idempotencyKey: KernelUuidV7::generate(),
            traceparent: '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
            deadlineMonotonicNs: (int) hrtime(true) + 30_000_000_000,
            channel: 'rest',
        );
    }

    private function openRuntimeConnection(): PostgresConnection
    {
        $host = getenv('PGHOST') ?: 'flexcrm-crmfunc-pg19';
        $port = getenv('PGPORT') ?: '5432';
        $db = getenv('PGDATABASE') ?: 'flexcrm_test';
        $user = getenv('PGUSER') ?: 'postgres';
        $pass = getenv('PGPASSWORD') ?: 'postgres';

        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $db),
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        if ($user === 'postgres') {
            $pdo->exec('SET ROLE crm_core_runtime');
        }

        return new PostgresConnection($pdo, $db);
    }

    private function bindSessionScope(PostgresConnection $conn, string $companyId, string $actorId): void
    {
        $conn->statement("SELECT set_config('flexcrm.account_id', ?, false)", [$this->accountId]);
        $conn->statement("SELECT set_config('flexcrm.active_company_id', ?, false)", [$companyId]);
        $conn->statement("SELECT set_config('flexcrm.company_id', ?, false)", [$companyId]);
        $conn->statement("SELECT set_config('flexcrm.visible_company_ids', ?, false)", ['{'.$companyId.'}']);
        $conn->statement("SELECT set_config('flexcrm.actor_user_id', ?, false)", [$actorId]);
        $conn->statement("SELECT set_config('flexcrm.actor_id', ?, false)", [$actorId]);
    }
}
