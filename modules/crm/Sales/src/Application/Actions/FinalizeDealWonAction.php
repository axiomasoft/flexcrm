<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexCrm\Modules\Sales\Application\Services\DealClosingOrchestrationService;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class FinalizeDealWonInput
{
    public function __construct(
        public string $dealId,
        public ?string $workflowExecutionId = null,
        public ?string $targetWonStageId = null,
    ) {}
}

final readonly class FinalizeDealWonOutput
{
    public function __construct(
        public string $dealId,
        public string $stageId,
        public string $status,
        public int $version,
        public string $closedAt,
    ) {}
}

/**
 * Internal event handler consuming `workflows.execution.completed.v1` to finalize a deal from
 * `closing_approval_pending` to `won` and emit `sales.deal.won.v1` (`DealWonFinalized`).
 */
final readonly class FinalizeDealWonAction
{
    public function __construct(
        private DealClosingOrchestrationService $orchestration,
    ) {}

    #[\NoDiscard]
    public function execute(FinalizeDealWonInput $input, OperationContext $ctx): FinalizeDealWonOutput
    {
        $deal = $this->orchestration->finalizeWon(
            dealId: $input->dealId,
            workflowExecutionId: $input->workflowExecutionId,
            targetWonStageId: $input->targetWonStageId,
            ctx: $ctx,
        );

        return new FinalizeDealWonOutput(
            dealId: $deal->id,
            stageId: $deal->stageId,
            status: $deal->status->value,
            version: $deal->version,
            closedAt: $deal->closedAt ?? gmdate('Y-m-d\TH:i:s\Z'),
        );
    }
}
