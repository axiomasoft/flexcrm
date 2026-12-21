<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Application\Queries\GetBoardCardsQuery;
use FlexCrm\Modules\Boards\Application\Services\BoardAutomationTriggerBridge;
use FlexCrm\Modules\Boards\Application\Services\StageBackedMoveCoordinator;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardPositionRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardVisibility;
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
        private ?BoardCardVisibility $visibility = null,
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

        if (! in_array($board->companyId, $ctx->visibleCompanyIds, true)) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.board_not_found', 'Board not found.');
        }

        if ($board->isPersonalPlan() && $board->ownerUserId !== $ctx->actorUserId->value) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.board_not_found', 'Board not found.');
        }

        if ($this->visibility !== null && ! $this->visibility->isEntityVisible($board, $entityType, $entityId, $ctx)) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.card_not_found', 'Card not found.');
        }

        $targetColumn = $this->columns->findById($board->id, $targetColumnId);
        if ($targetColumn === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.column_not_found', 'Target board column not found.');
        }

        $prePosition = $this->positions->findCardPosition($board->id, $entityType, $entityId);
        $fenceColumnIds = [$targetColumn->id];
        if ($prePosition !== null && $prePosition->columnId !== $targetColumn->id) {
            $fenceColumnIds[] = $prePosition->columnId;
        }

        /** @var array{savedPos: BoardCardPosition, wipDecision: array{wipSoftWarning: bool, projectedCount: int}, alreadyInTargetColumn: bool} $txResult */
        $txResult = $this->positions->withColumnFence($board->id, $fenceColumnIds, function () use ($board, $targetColumn, $entityType, $entityId, $in, $ctx): array {
            $currentPosition = $this->positions->findCardPosition($board->id, $entityType, $entityId);
            $alreadyInTargetColumn = $currentPosition !== null && $currentPosition->columnId === $targetColumn->id;

            if ($in->expectedVersion !== null && $in->expectedVersion !== '') {
                $currentColId = $currentPosition?->columnId;
                $currentRankKey = $currentPosition?->rankKey ?? 'z';
                $currentLinkedStageId = null;
                if ($currentColId !== null) {
                    $currentCol = $this->columns->findById($board->id, $currentColId);
                    $currentLinkedStageId = $currentCol?->linkedStageId;
                } elseif ($board->isPersonalPlan()) {
                    $allCols = $this->columns->listByBoard($board->id);
                    $effectiveCol = $this->columnResolver->resolveEffectiveColumn($board, $allCols, null);
                    $currentColId = $effectiveCol->id;
                    $currentLinkedStageId = $effectiveCol->linkedStageId;
                }

                if ($currentColId === null) {
                    throw new DomainProblem(
                        ProblemCategory::Conflict,
                        'boards.position_version_conflict',
                        'Card position version does not match current server state.',
                    );
                }

                $actualVersion = GetBoardCardsQuery::computePositionVersion(
                    boardId: $board->id,
                    companyId: $board->companyId,
                    entityType: $entityType,
                    entityId: $entityId,
                    columnId: $currentColId,
                    rankKey: $currentRankKey,
                    linkedStageId: $currentLinkedStageId,
                );

                if (! hash_equals($actualVersion, $in->expectedVersion)) {
                    throw new DomainProblem(
                        ProblemCategory::Conflict,
                        'boards.position_version_conflict',
                        'Card position version conflict; reload board state before retrying.',
                        context: ['board_id' => $board->id, 'entity_id' => $entityId],
                    );
                }
            }

            // Validate neighbor ranks against visible cards in target column when provided.
            if ($in->prevRankKey !== null || $in->nextRankKey !== null) {
                $targetCards = $this->positions->listByBoard($board->id, $targetColumn->id, null, 512);
                $visibleNeighborRanks = [];
                $otherCards = [];
                foreach ($targetCards as $card) {
                    if ($card->entityType === $entityType && $card->entityId === $entityId) {
                        continue;
                    }
                    $otherCards[] = $card;
                }
                if ($this->visibility !== null && $otherCards !== []) {
                    $idsByType = [];
                    foreach ($otherCards as $card) {
                        $idsByType[$card->entityType][] = $card->entityId;
                    }
                    $visibleSet = [];
                    foreach ($idsByType as $type => $ids) {
                        foreach ($this->visibility->filterVisibleEntityIds($board, $type, $ids, $ctx) as $id) {
                            $visibleSet[$type."\0".$id] = true;
                        }
                    }
                    foreach ($otherCards as $card) {
                        if (isset($visibleSet[$card->entityType."\0".$card->entityId])) {
                            $visibleNeighborRanks[$card->rankKey] = true;
                        }
                    }
                } else {
                    foreach ($otherCards as $card) {
                        $visibleNeighborRanks[$card->rankKey] = true;
                    }
                }

                if ($in->prevRankKey !== null && ! isset($visibleNeighborRanks[$in->prevRankKey])) {
                    throw new DomainProblem(
                        ProblemCategory::Conflict,
                        'boards.neighbor_rank_conflict',
                        'Previous neighbor rank no longer exists in target column.',
                    );
                }
                if ($in->nextRankKey !== null && ! isset($visibleNeighborRanks[$in->nextRankKey])) {
                    throw new DomainProblem(
                        ProblemCategory::Conflict,
                        'boards.neighbor_rank_conflict',
                        'Next neighbor rank no longer exists in target column.',
                    );
                }
            }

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

            return [
                'savedPos' => $savedPos,
                'wipDecision' => $wipDecision,
                'alreadyInTargetColumn' => $alreadyInTargetColumn,
            ];
        });

        $savedPos = $txResult['savedPos'];
        $wipDecision = $txResult['wipDecision'];
        $alreadyInTargetColumn = $txResult['alreadyInTargetColumn'];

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

        $positionVersion = GetBoardCardsQuery::computePositionVersion(
            boardId: $savedPos->boardId,
            companyId: $savedPos->companyId,
            entityType: $savedPos->entityType,
            entityId: $savedPos->entityId,
            columnId: $savedPos->columnId,
            rankKey: $savedPos->rankKey,
            linkedStageId: $targetColumn->linkedStageId,
        );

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
            positionVersion: $positionVersion,
        );
    }
}
