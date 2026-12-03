<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Application\Services\BoardAutomationTriggerBridge;
use FlexCrm\Modules\Boards\Application\Services\StageBackedMoveCoordinator;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardPositionRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardColumnRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardRepository;
use FlexCrm\Modules\Boards\Domain\Entities\BoardCardPosition;
use FlexCrm\Modules\Boards\Domain\Services\BoardColumnResolver;
use FlexCrm\Modules\Boards\Domain\Services\FractionalRankAllocator;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'boards.cards.move',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Move a card on a stage_backed, board_custom, or personal_plan board using LexoRank Base-62 with 2-byte jitter',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/boards/{boardId}/cards/move')]
#[ExposeWire(path: '/internal/v1/boards/cards/move', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'boards_move_card',
    description: 'Move a card across or within board columns using LexoRank Base-62 with 2-byte jitter, WIP guards, and stage transition coordination.',
)]
#[RequiresPermission('boards.card.move', resourceParam: 'boardId')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'boards.core.enabled')]
final readonly class MoveBoardCardAction
{
    public function __construct(
        private BoardRepository $boards,
        private BoardColumnRepository $columns,
        private BoardCardPositionRepository $positions,
        private StageBackedMoveCoordinator $stageCoordinator,
        private BoardAutomationTriggerBridge $automationBridge = new BoardAutomationTriggerBridge(),
        private FractionalRankAllocator $rankAllocator = new FractionalRankAllocator(),
        private BoardColumnResolver $columnResolver = new BoardColumnResolver(),
        private ?RebalanceColumnWindowAction $rebalanceAction = null,
    ) {}

    #[\NoDiscard]
    public function execute(MoveBoardCardInput $in, OperationContext $ctx): MoveBoardCardOutput
    {
        $boardId = strtolower(trim($in->boardId));
        $targetColumnId = strtolower(trim($in->targetColumnId));
        $entityType = strtolower(trim($in->entityType));
        $entityId = strtolower(trim($in->entityId));

        $board = $this->boards->findById($boardId);
        if ($board === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.board_not_found', 'Board not found.');
        }

        if ($board->isPersonalPlan() && $board->ownerUserId !== $ctx->actorUserId->value) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.board_not_found', 'Board not found.');
        }

        $targetColumn = $this->columns->findById($board->id, $targetColumnId);
        if ($targetColumn === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.column_not_found', 'Target board column not found.');
        }

        $currentPosition = $this->positions->findCardPosition($board->id, $entityType, $entityId);
        $alreadyInTargetColumn = $currentPosition !== null && $currentPosition->columnId === $targetColumn->id;
        $currentCount = $this->positions->countByColumn($board->id, $targetColumn->id);

        $wipDecision = $this->columnResolver->checkWipLimitsOnMove(
            board: $board,
            targetColumn: $targetColumn,
            currentTargetColumnCount: $currentCount,
            alreadyInTargetColumn: $alreadyInTargetColumn,
        );

        // Enforce anti-loop causation_depth <= 8 before committing mutation
        $this->automationBridge->assertCausationDepthAllowed(
            board: $board,
            targetColumn: $targetColumn,
            causationDepth: $in->causationDepth,
            willTriggerEntry: ! $alreadyInTargetColumn,
        );

        $newRankKey = $this->rankAllocator->allocate($in->prevRankKey, $in->nextRankKey, true);

        if ($board->isStageBacked()) {
            $savedPos = $this->stageCoordinator->moveStageBackedCard(
                board: $board,
                targetColumn: $targetColumn,
                entityType: $entityType,
                entityId: $entityId,
                newRankKey: $newRankKey,
                fromStageId: $in->fromStageId,
                sprintId: $in->sprintId ?? $currentPosition?->sprintId,
                ctx: $ctx,
            );
        } else {
            $savedPos = $this->positions->upsertPosition(new BoardCardPosition(
                boardId: $board->id,
                entityType: $entityType,
                entityId: $entityId,
                companyId: $board->companyId,
                columnId: $targetColumn->id,
                rankKey: $newRankKey,
                sprintId: $in->sprintId ?? $currentPosition?->sprintId,
            ));
        }

        $automationResult = ['triggeredCount' => 0, 'nextCausationDepth' => $in->causationDepth];
        if (! $alreadyInTargetColumn && ! $board->isPersonalPlan() && $targetColumn->autoMutations !== []) {
            $automationResult = $this->automationBridge->triggerColumnEntry(
                board: $board,
                targetColumn: $targetColumn,
                entityType: $entityType,
                entityId: $entityId,
                causationDepth: $in->causationDepth,
                correlationId: $ctx->operationId->value,
            );
        }

        $rebalanceScheduled = $this->rankAllocator->needsRebalance($savedPos->rankKey);
        if ($rebalanceScheduled && $this->rebalanceAction !== null) {
            $ignored = $this->rebalanceAction->execute(
                new RebalanceColumnWindowInput(
                    boardId: $board->id,
                    columnId: $targetColumn->id,
                    windowSize: FractionalRankAllocator::MAX_REBALANCE_WINDOW,
                    aroundRankKey: $savedPos->rankKey,
                ),
                $ctx,
            );
            unset($ignored);
        }

        $notificationsEmitted = (! $alreadyInTargetColumn && $this->columnResolver->shouldEmitMoveNotifications($board)) ? 1 : 0;

        return new MoveBoardCardOutput(
            boardId: $savedPos->boardId,
            entityType: $savedPos->entityType,
            entityId: $savedPos->entityId,
            columnId: $savedPos->columnId,
            rankKey: $savedPos->rankKey,
            wipSoftWarning: $wipDecision['wipSoftWarning'],
            rebalanceScheduled: $rebalanceScheduled,
            automationsTriggered: $automationResult['triggeredCount'],
            notificationsEmitted: $notificationsEmitted,
        );
    }
}
