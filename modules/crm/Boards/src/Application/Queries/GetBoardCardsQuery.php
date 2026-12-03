<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardAggregatePolicyResolver;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardPositionRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardColumnRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\ColumnAggregateCalculator;
use FlexCrm\Modules\Boards\Domain\Services\BoardColumnResolver;
use FlexCrm\Modules\Boards\Presentation\Projection\BoardColumnSummaryProjector;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'boards.cards.get',
    mutation: false,
    summary: 'Get ordered board columns, positioned cards, and FLS-oracle-safe column summaries',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/boards/{boardId}/cards')]
#[ExposeWire(path: '/internal/v1/boards/cards/get', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'boards_get_cards',
    description: 'Fetch ordered board columns, Base-62 ranked cards, and FLS-redacted column aggregate totals.',
    readOnlyHint: true,
)]
#[RequiresPermission('boards.board.view', resourceParam: 'boardId')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'boards.core.enabled')]
final readonly class GetBoardCardsQuery
{
    public function __construct(
        private BoardRepository $boards,
        private BoardColumnRepository $columns,
        private BoardCardPositionRepository $positions,
        private ColumnAggregateCalculator $aggregates,
        private ?BoardAggregatePolicyResolver $aggregatePolicy = null,
        private BoardColumnResolver $columnResolver = new BoardColumnResolver(),
        private BoardColumnSummaryProjector $summaryProjector = new BoardColumnSummaryProjector(),
    ) {}

    #[\NoDiscard]
    public function execute(GetBoardCardsInput $in, OperationContext $ctx): GetBoardCardsOutput
    {
        $boardId = strtolower(trim($in->boardId));
        $board = $this->boards->findById($boardId);
        if ($board === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.board_not_found', 'Board not found.');
        }

        if ($board->isPersonalPlan() && $board->ownerUserId !== $ctx->actorUserId->value) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.board_not_found', 'Board not found.');
        }

        $clampedLimit = max(1, min(50, $in->limit));
        $boardColumns = $this->columns->listByBoard($board->id);
        $cardPositions = $this->positions->listByBoard(
            boardId: $board->id,
            columnId: $in->columnId !== null ? strtolower(trim($in->columnId)) : null,
            sprintId: $in->sprintId !== null ? strtolower(trim($in->sprintId)) : null,
            limit: $clampedLimit,
        );

        $rawTotals = $this->aggregates->calculateByColumn($board->id);
        $policy = $this->aggregatePolicy !== null
            ? $this->aggregatePolicy->resolveAggregatePolicy($board, $ctx)
            : ['canReadField' => false, 'preventAggInference' => true];

        $serializedColumns = [];
        foreach ($boardColumns as $col) {
            $stat = $rawTotals[$col->id] ?? [
                'visible_sum_minor' => 0,
                'masked_rows_count' => 0,
                'total_rows_count' => 0,
            ];

            $summary = $this->summaryProjector->projectColumnAggregate(
                columnId: $col->id,
                visibleSumMinor: $stat['visible_sum_minor'],
                maskedRowsCount: $stat['masked_rows_count'],
                totalRowsCount: $stat['total_rows_count'],
                canReadField: $policy['canReadField'],
                preventAggInference: $policy['preventAggInference'],
            );

            $serializedColumns[] = [
                'column_id' => $col->id,
                'title' => $col->title,
                'rank_key' => $col->rankKey,
                'linked_stage_id' => $col->linkedStageId,
                'wip_limit_soft' => $col->wipLimitSoft,
                'wip_limit_hard' => $col->wipLimitHard,
                'is_default_unplanned' => $col->isDefaultUnplanned,
                'is_terminal_done' => $col->isTerminalDone,
                'card_count' => $summary['card_count'],
                'sum_minor' => $summary['sum_minor'],
                'masked_rows_count' => $summary['masked_rows_count'],
                'redacted' => $summary['redacted'],
            ];
        }

        $positionedEntityIds = [];
        $serializedCards = [];
        foreach ($cardPositions as $pos) {
            $positionedEntityIds[$pos->entityId] = true;
            $serializedCards[] = [
                'column_id' => $pos->columnId,
                'entity_type' => $pos->entityType,
                'entity_id' => $pos->entityId,
                'rank_key' => $pos->rankKey,
                'sprint_id' => $pos->sprintId,
                'updated_at' => $pos->updatedAt,
            ];
        }

        if ($board->isPersonalPlan() && $in->candidateEntityIds !== [] && $boardColumns !== []) {
            $filterColumnId = $in->columnId !== null ? strtolower(trim($in->columnId)) : null;
            foreach ($in->candidateEntityIds as $rawEntityId) {
                $candidateId = strtolower(trim($rawEntityId));
                if ($candidateId === '' || isset($positionedEntityIds[$candidateId]) || count($serializedCards) >= $clampedLimit) {
                    continue;
                }
                $effectiveCol = $this->columnResolver->resolveEffectiveColumn($board, $boardColumns, null);
                if ($filterColumnId !== null && $effectiveCol->id !== $filterColumnId) {
                    continue;
                }
                $positionedEntityIds[$candidateId] = true;
                $serializedCards[] = [
                    'column_id' => $effectiveCol->id,
                    'entity_type' => $board->entityType,
                    'entity_id' => $candidateId,
                    'rank_key' => 'z',
                    'sprint_id' => null,
                    'updated_at' => '',
                ];
            }
        }

        return new GetBoardCardsOutput(
            boardId: $board->id,
            columnMode: $board->columnMode,
            columns: $serializedColumns,
            cards: $serializedCards,
        );
    }
}
