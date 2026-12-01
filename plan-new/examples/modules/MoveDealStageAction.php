<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\StateMachine\StateMachine;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Sales\Application\Dtos\MoveDealStageInput;
use FlexCrm\Modules\Sales\Application\Dtos\MoveDealStageOutput;
use FlexCrm\Modules\Sales\Domain\Contracts\DealRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\StageGateValidator;
use FlexCrm\Modules\Sales\Domain\Events\DealStageMovedV1;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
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

/**
 * Golden reference Action: ONE class simultaneously serves REST OpenAPI 3.1, signed Wire RPC,
 * and executable MCP tool `sales_move_deal_stage` via `OperationPipeline` (`Tx0 -> Tx1 -> Tx0`).
 * ZERO duplicate controller, Wire endpoint, or JSON-stub MCP contributor classes!
 */
#[Operation(
    id: 'sales.deal.move_stage',
    summary: 'Transition a deal to a target pipeline stage under StateMachineSqlGuard and OCC',
    idempotency: IdempotencyPolicy::Required24h,
    hitl: HitlPolicy::AlwaysForAgent,
)]
#[ExposeRest(method: HttpMethod::Post, path: '/api/v1/sales/deals/{dealId}/move-stage')]
#[ExposeWire(path: '/internal/v1/sales/deals/move-stage', allowedCallers: ['crm', 'ai', 'messenger'])]
#[ExposeMcp(name: 'sales_move_deal_stage', readOnlyHint: false, destructiveHint: false, idempotentHint: true)]
#[RequiresEntitlement(slot: 'plan:base', feature: 'sales.core.enabled')]
#[RequiresPermission(permission: 'sales.deal.move_stage', resourceParam: 'dealId')]
final readonly class MoveDealStageAction
{
    public function __construct(
        private DealRepository $deals,
        private StageGateValidator $stageGates,
        private StateMachine $stateMachine,
        private OutboxWriter $outbox,
    ) {}

    #[\NoDiscard]
    public function execute(MoveDealStageInput $input, OperationContext $ctx): MoveDealStageOutput
    {
        $deal = $this->deals->findForUpdate($input->dealId)
            ?? throw SalesProblems::dealNotFound($input->dealId);

        if ($deal->version() !== $input->expectedVersion) {
            throw SalesProblems::versionConflict($input->dealId, $input->expectedVersion);
        }

        $this->stageGates->assertCanEnter($deal, $input->targetStageId, $input->lostReasonCode);
        $previousStageId = $deal->stageId();

        $transitionedAt = $this->stateMachine->fire(
            entityType: 'sales.deal',
            table: 'sales.deals',
            entity: $deal,
            targetState: $input->targetStageId,
            apply: function () use ($deal, $input): string {
                $now = gmdate('Y-m-d\TH:i:s\Z');
                $deal->moveToStage($input->targetStageId, $input->lostReasonCode, $now);
                $this->deals->saveStageTransition($deal, $input->expectedVersion);
                return $now;
            },
        );

        $this->outbox->publish(new DealStageMovedV1(
            accountId: $ctx->accountId,
            companyId: $ctx->activeCompanyId,
            dealId: $deal->id(),
            previousStageId: $previousStageId,
            currentStageId: $input->targetStageId,
            actorUserId: $ctx->actorUserId,
            correlationId: $ctx->correlationId,
            causationDepth: $ctx->causationDepth + 1,
        ));

        return new MoveDealStageOutput(
            dealId: $deal->id(),
            previousStageId: $previousStageId,
            currentStageId: $deal->stageId(),
            newVersion: $deal->version(),
            amountMinorUnits: $deal->amountMinorUnits(),
            currencyCode: $deal->currencyCode(),
            transitionedAtIso8601: $transitionedAt,
        );
    }
}
