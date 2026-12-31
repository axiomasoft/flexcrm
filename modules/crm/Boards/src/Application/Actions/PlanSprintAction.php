<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardPositionRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardColumnRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardRepository;
use FlexCrm\Modules\Boards\Domain\Services\FractionalRankAllocator;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(
    id: 'boards.sprints.plan',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Plan a Scrum sprint by assigning backlog cards to sprint_id and allocating Base-62 ranks',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/boards/{boardId}/sprints/plan')]
#[ExposeWire(path: '/internal/v1/boards/sprints/plan', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'boards_plan_sprint',
    description: 'Plan a sprint on a Scrum/project board by assigning selected cards to sprint_id with monotonic Base-62 ranks.',
)]
#[RequiresPermission('boards.sprint.plan', resourceParam: 'boardId')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'boards.scrum.enabled')]
final readonly class PlanSprintAction
{
    public function __construct(
        private BoardRepository $boards,
        private BoardColumnRepository $columns,
        private BoardCardPositionRepository $positions,
        private FractionalRankAllocator $rankAllocator = new FractionalRankAllocator(),
    ) {}

    #[\NoDiscard]
    public function execute(PlanSprintInput $in, OperationContext $ctx): PlanSprintOutput
    {
        $boardId = strtolower(trim($in->boardId));
        $sprintId = strtolower(trim($in->sprintId));
        $targetColumnId = strtolower(trim($in->targetColumnId));
        $entityType = strtolower(trim($in->entityType));

        $board = $this->boards->findById($boardId);
        if ($board === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.board_not_found', 'Board not found.');
        }

        $column = $this->columns->findById($board->id, $targetColumnId);
        if ($column === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.column_not_found', 'Target sprint column not found.');
        }

        $uniqueIds = [];
        foreach ($in->entityIds as $rawId) {
            $trimmed = strtolower(trim($rawId));
            if ($trimmed !== '') {
                $uniqueIds[$trimmed] = $trimmed;
            }
        }
        $entityIdList = array_values($uniqueIds);
        if ($entityIdList === []) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.empty_sprint_cards', 'At least one entityId is required to plan a sprint.');
        }

        $assigned = $this->positions->withColumnFence($board->id, [$column->id], function () use ($board, $column, $entityType, $entityIdList, $sprintId): int {
            if ($board->isBoardCustom() && $column->wipLimitHard !== null) {
                $existingCount = $this->positions->countByColumn($board->id, $column->id);
                if ($existingCount + count($entityIdList) > $column->wipLimitHard) {
                    throw new DomainProblem(
                        ProblemCategory::Conflict,
                        'boards.wip_hard_limit_exceeded',
                        'Sprint batch exceeds target column wip_limit_hard.',
                    );
                }
            }

            $existingCards = $this->positions->listByBoard($board->id, $column->id, null, 200);
            $lastRank = $existingCards !== [] ? $existingCards[array_key_last($existingCards)]->rankKey : null;

            $batch = [];
            foreach ($entityIdList as $entityId) {
                $nextRank = $this->rankAllocator->allocate($lastRank, null, true);
                $batch[] = [
                    'entityType' => $entityType,
                    'entityId' => $entityId,
                    'rankKey' => $nextRank,
                ];
                $lastRank = $nextRank;
            }

            return $this->positions->assignSprintBatch(
                boardId: $board->id,
                companyId: $board->companyId,
                columnId: $column->id,
                sprintId: $sprintId,
                cards: $batch,
            );
        });

        return new PlanSprintOutput(
            boardId: $board->id,
            sprintId: $sprintId,
            columnId: $column->id,
            plannedCardsCount: $assigned,
        );
    }
}
