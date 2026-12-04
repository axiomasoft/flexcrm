<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexCrm\Modules\Sales\Application\Services\DealClosingOrchestrationService;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class MoveDealStageInput
{
    public function __construct(
        #[FromRoute]
        public string $dealId,
        public string $targetStageId,
        public int $expectedVersion,
        public ?string $lostReasonCode = null,
    ) {}
}

final readonly class MoveDealStageOutput
{
    public function __construct(
        public string $dealId,
        public string $previousStageId,
        public string $currentStageId,
        public string $status,
        public bool $closingApprovalPending,
        public int $newVersion,
        public int $amountMinor,
        public string $amountCurrency,
    ) {}
}

#[Operation(
    id: 'sales.deal.move_stage',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Move a deal to a target pipeline stage under StateMachineSqlGuard, OCC, and HITL ConfirmationGate.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/deals/{dealId}/move-stage')]
#[ExposeWire(path: '/internal/v1/sales/deals/move-stage', allowedCallers: ['crm', 'ai', 'messenger'], mutation: true)]
#[ExposeMcp(
    name: 'sales_move_deal_stage',
    description: 'Transition a Sales deal to a target stage (won initiates closing_approval_pending via Workflows).',
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'sales.deal.move_stage', resourceParam: 'dealId')]
#[RequiresEntitlement(featureKey: 'sales.pipelines.enabled', appSlot: 'plan:base')]
final readonly class MoveDealStageAction
{
    public function __construct(
        private DealClosingOrchestrationService $orchestration,
    ) {}

    #[\NoDiscard]
    public function execute(MoveDealStageInput $input, OperationContext $ctx): MoveDealStageOutput
    {
        $result = $this->orchestration->moveStage(
            dealId: $input->dealId,
            targetStageId: $input->targetStageId,
            expectedVersion: $input->expectedVersion,
            lostReasonCode: $input->lostReasonCode,
            ctx: $ctx,
        );
        $deal = $result['deal'];

        return new MoveDealStageOutput(
            dealId: $deal->id,
            previousStageId: $result['previous_stage_id'],
            currentStageId: $deal->stageId,
            status: $deal->status->value,
            closingApprovalPending: $result['closing_approval_pending'],
            newVersion: $deal->version,
            amountMinor: $deal->amountMinor,
            amountCurrency: $deal->amountCurrency,
        );
    }
}
