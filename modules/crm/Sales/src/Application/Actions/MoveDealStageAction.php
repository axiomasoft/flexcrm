<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexCrm\Modules\Sales\Application\Services\DealClosingOrchestrationService;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
