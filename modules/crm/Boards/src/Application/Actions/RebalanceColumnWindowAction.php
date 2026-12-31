<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardPositionRepository;
use FlexCrm\Modules\Boards\Domain\Entities\BoardCardPosition;
use FlexCrm\Modules\Boards\Domain\Services\FractionalRankAllocator;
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
    id: 'boards.columns.rebalance_window',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Locally rebalance a window W <= 512 of board card rank keys under FOR UPDATE SKIP LOCKED back to <= 5 bytes',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/boards/{boardId}/columns/rebalance')]
#[ExposeWire(path: '/internal/v1/boards/columns/rebalance-window', allowedCallers: ['crm'], mutation: true)]
#[RequiresPermission('boards.card.move', resourceParam: 'boardId')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'boards.core.enabled')]
final readonly class RebalanceColumnWindowAction
{
    public function __construct(
        private BoardCardPositionRepository $positions,
        private FractionalRankAllocator $rankAllocator = new FractionalRankAllocator(),
    ) {}

    #[\NoDiscard]
    public function execute(RebalanceColumnWindowInput $in, OperationContext $ctx): RebalanceColumnWindowOutput
    {
        if ($in->windowSize < 1 || $in->windowSize > FractionalRankAllocator::MAX_REBALANCE_WINDOW) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'boards.invalid_rebalance_window',
                sprintf('Rebalance window W must be between 1 and %d.', FractionalRankAllocator::MAX_REBALANCE_WINDOW),
            );
        }

        $boardId = strtolower(trim($in->boardId));
        $columnId = strtolower(trim($in->columnId));

        /** @var array{rebalancedCount: int, maxKeyLengthAfter: int} $result */
        $result = $this->positions->withColumnFence($boardId, [$columnId], fn (): array => $this->positions->rebalanceColumnWindowSkipLocked(
            boardId: $boardId,
            columnId: $columnId,
            windowSize: $in->windowSize,
            rebalanceCallback: function (array $lockedPositions, ?string $lowerExclusive, ?string $upperExclusive): array {
                /** @var list<BoardCardPosition> $lockedPositions */
                if ($lockedPositions === []) {
                    return [];
                }

                return $this->rankAllocator->rebalanceKeys(
                    count: count($lockedPositions),
                    lowerExclusive: $lowerExclusive,
                    upperExclusive: $upperExclusive,
                );
            },
            aroundRankKey: $in->aroundRankKey,
        ));

        return new RebalanceColumnWindowOutput(
            boardId: $boardId,
            columnId: $columnId,
            rebalancedCount: $result['rebalancedCount'],
            maxKeyLengthAfter: $result['maxKeyLengthAfter'],
        );
    }
}
