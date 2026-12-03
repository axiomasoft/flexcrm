<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardPositionRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\StageTransitionGateway;
use FlexCrm\Modules\Boards\Domain\Entities\Board;
use FlexCrm\Modules\Boards\Domain\Entities\BoardCardPosition;
use FlexCrm\Modules\Boards\Domain\Entities\BoardColumn;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Coordinates atomic `stage_backed` card moves (`StageGateValidator` + `AzGuard` via `StageTransitionGateway`
 * + `boards.board_card_positions` update) within a single transaction (`domains/03` §6.1).
 */
final readonly class StageBackedMoveCoordinator
{
    public function __construct(
        private StageTransitionGateway $stageGateway,
        private BoardCardPositionRepository $positions,
    ) {}

    #[\NoDiscard]
    public function moveStageBackedCard(
        Board $board,
        BoardColumn $targetColumn,
        string $entityType,
        string $entityId,
        string $newRankKey,
        ?string $fromStageId,
        ?string $sprintId,
        OperationContext $ctx,
    ): BoardCardPosition {
        if ($targetColumn->linkedStageId === null || $targetColumn->linkedStageId === '') {
            throw new DomainProblem(
                ProblemCategory::Conflict,
                'boards.stage_backed_column_missing_stage',
                sprintf('Column "%s" on stage_backed board lacks linked_stage_id.', $targetColumn->id),
                context: ['board_id' => $board->id, 'column_id' => $targetColumn->id],
            );
        }

        $beforeUpsert = null;
        if ($fromStageId !== $targetColumn->linkedStageId) {
            $targetStageId = $targetColumn->linkedStageId;
            $beforeUpsert = function () use ($entityType, $entityId, $fromStageId, $targetStageId, $ctx): void {
                $this->stageGateway->transitionStage(
                    entityType: $entityType,
                    entityId: $entityId,
                    fromStageId: $fromStageId,
                    toStageId: $targetStageId,
                    ctx: $ctx,
                );
            };
        }

        return $this->positions->upsertPosition(
            new BoardCardPosition(
                boardId: $board->id,
                entityType: $entityType,
                entityId: $entityId,
                companyId: $board->companyId,
                columnId: $targetColumn->id,
                rankKey: $newRankKey,
                sprintId: $sprintId,
            ),
            $beforeUpsert,
        );
    }
}
