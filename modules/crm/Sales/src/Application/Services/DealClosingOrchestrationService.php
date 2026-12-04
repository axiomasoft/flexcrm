<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Services;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\StateMachine\InvalidTransitionException;
use FlexChassis\Kernel\StateMachine\StateMachine;
use FlexChassis\Kernel\StateMachine\TransitionGraph;
use FlexCrm\Modules\Sales\Domain\Contracts\DealRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\PipelineRepository;
use FlexCrm\Modules\Sales\Domain\Entities\Deal;
use FlexCrm\Modules\Sales\Domain\Entities\Stage;
use FlexCrm\Modules\Sales\Domain\Enums\DealClosingStatus;
use FlexCrm\Modules\Sales\Domain\Events\DealWonFinalized;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Orchestrates guarded deal stage transitions and two-phase `closing_approval_pending -> won` closing.
 */
final readonly class DealClosingOrchestrationService
{
    public const string CLOSING_APPROVAL_REQUESTED_EVENT = 'sales.deal.closing_approval_requested.v1';

    public const string DEAL_STAGE_CHANGED_EVENT = 'sales.deal.stage_changed.v1';

    public const string CORE_ENTITY_UPDATED_EVENT = 'core.entity.updated.v1';

    public function __construct(
        private DealRepository $deals,
        private PipelineRepository $pipelines,
        private StateMachineSqlGuard $sqlGuard = new StateMachineSqlGuard(),
    ) {}

    /**
     * @return array{
     *     deal: Deal,
     *     previous_stage_id: string,
     *     previous_status: DealClosingStatus,
     *     closing_approval_pending: bool
     * }
     */
    #[\NoDiscard]
    public function moveStage(
        string $dealId,
        string $targetStageId,
        int $expectedVersion,
        ?string $lostReasonCode,
        OperationContext $ctx,
    ): array {
        $companyId = $this->requireCompanyId($ctx);
        $rawDeal = $this->deals->findForUpdate($companyId, $dealId)
            ?? throw SalesProblems::dealNotFound($dealId);
        $deal = Deal::fromRecord($rawDeal);

        if ($deal->version !== $expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'sales.version_conflict',
                detail: 'Deal was modified concurrently; reload and retry.',
                context: ['deal_id' => $dealId, 'expected_version' => $expectedVersion],
            );
        }

        $rawStage = $this->pipelines->findStageById($companyId, $targetStageId)
            ?? throw SalesProblems::fromCode('stage_not_found', 404, 'Target stage not found.');
        $targetStage = Stage::fromRecord($rawStage);

        if ($targetStage->pipelineId !== $deal->pipelineId) {
            throw SalesProblems::fromCode('stage_pipeline_mismatch', 409, 'The destination stage must belong to the deal pipeline.');
        }

        $previousStageId = $deal->stageId;
        $previousStatus = $deal->status;
        $targetSemantics = $targetStage->semantics;
        $nowIso = gmdate('Y-m-d\TH:i:s\Z');
        $updatedDeal = $deal->moveToStage($targetStageId, $targetSemantics, $lostReasonCode, $nowIso);
        $isPendingWon = $targetSemantics === DealClosingStatus::Won;

        $savedRow = $this->runGuardedTransition($deal->status->value, $updatedDeal->status->value, function () use (
            $companyId,
            $deal,
            $updatedDeal,
            $expectedVersion,
        ): array {
            return $this->deals->saveStageTransition($companyId, $deal->id, $expectedVersion, [
                'stage_id' => $updatedDeal->stageId,
                'status' => $updatedDeal->status->value,
                'lost_reason_code' => $updatedDeal->lostReasonCode,
                'pending_gate_stage_id' => $updatedDeal->pendingGateStageId,
                'closed_at' => $updatedDeal->closedAt,
            ]);
        });

        $savedDeal = Deal::fromRecord($savedRow);

        if ($isPendingWon) {
            $this->deals->publishEvent(
                $this->buildLifecycleEvent(
                    eventType: self::CLOSING_APPROVAL_REQUESTED_EVENT,
                    orderingKey: 'sales:deal:'.$savedDeal->id,
                    payload: [
                        'account_id' => $ctx->accountId->value,
                        'company_id' => $companyId,
                        'deal_id' => $savedDeal->id,
                        'pipeline_id' => $savedDeal->pipelineId,
                        'from_stage_id' => $previousStageId,
                        'target_won_stage_id' => $targetStageId,
                        'status' => $savedDeal->status->value,
                        'amount_minor' => $savedDeal->amountMinor,
                        'amount_currency' => $savedDeal->amountCurrency,
                        'actor_user_id' => $ctx->actorUserId->value,
                    ],
                ),
                $ctx,
            );
        } else {
            $this->deals->publishEvent(
                $this->buildLifecycleEvent(
                    eventType: self::DEAL_STAGE_CHANGED_EVENT,
                    orderingKey: 'sales:deal:'.$savedDeal->id,
                    payload: [
                        'account_id' => $ctx->accountId->value,
                        'company_id' => $companyId,
                        'deal_id' => $savedDeal->id,
                        'previous_stage_id' => $previousStageId,
                        'current_stage_id' => $savedDeal->stageId,
                        'status' => $savedDeal->status->value,
                        'actor_user_id' => $ctx->actorUserId->value,
                    ],
                ),
                $ctx,
            );
        }

        $this->deals->publishEvent(
            $this->buildLifecycleEvent(
                eventType: self::CORE_ENTITY_UPDATED_EVENT,
                orderingKey: 'sales:deal:'.$savedDeal->id,
                payload: [
                    'entity_type' => 'sales.deal',
                    'entity_id' => $savedDeal->id,
                    'changed_field_keys' => ['stage_id', 'status'],
                    'status_from' => $previousStatus->value,
                    'status_to' => $savedDeal->status->value,
                    'is_closed' => $savedDeal->status->isClosed(),
                ],
            ),
            $ctx,
        );

        return [
            'deal' => $savedDeal,
            'previous_stage_id' => $previousStageId,
            'previous_status' => $previousStatus,
            'closing_approval_pending' => $isPendingWon,
        ];
    }

    #[\NoDiscard]
    public function finalizeWon(
        string $dealId,
        ?string $workflowExecutionId,
        ?string $targetWonStageId,
        OperationContext $ctx,
    ): Deal {
        $companyId = $this->requireCompanyId($ctx);
        $rawDeal = $this->deals->findForUpdate($companyId, $dealId)
            ?? throw SalesProblems::dealNotFound($dealId);
        $deal = Deal::fromRecord($rawDeal);

        $wonStageId = $targetWonStageId ?? $deal->pendingGateStageId;
        if ($wonStageId === null) {
            $wonStage = $this->pipelines->findStageBySemantics($companyId, $deal->pipelineId, DealClosingStatus::Won->value)
                ?? throw SalesProblems::fromCode('won_stage_not_found', 409, 'Pipeline has no won stage configured.');
            $wonStageId = (string) $wonStage['id'];
        }

        $closedAt = gmdate('Y-m-d\TH:i:s\Z');
        $finalized = $deal->finalizeWon($wonStageId, $closedAt);

        $savedRow = $this->runGuardedTransition($deal->status->value, $finalized->status->value, function () use (
            $companyId,
            $deal,
            $finalized,
        ): array {
            return $this->deals->saveStageTransition($companyId, $deal->id, $deal->version, [
                'stage_id' => $finalized->stageId,
                'status' => $finalized->status->value,
                'pending_gate_stage_id' => null,
                'closed_at' => $finalized->closedAt,
            ]);
        });

        $savedDeal = Deal::fromRecord($savedRow);
        $this->deals->publishEvent(
            new DealWonFinalized(
                accountId: $ctx->accountId->value,
                companyId: $companyId,
                dealId: $savedDeal->id,
                pipelineId: $savedDeal->pipelineId,
                stageId: $savedDeal->stageId,
                clientCompanyId: $savedDeal->clientCompanyId,
                ownerUserId: $savedDeal->ownerUserId,
                amountMinor: $savedDeal->amountMinor,
                amountCurrency: $savedDeal->amountCurrency,
                closedAt: $savedDeal->closedAt ?? $closedAt,
                workflowExecutionId: $workflowExecutionId,
            ),
            $ctx,
        );

        return $savedDeal;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function runGuardedTransition(string $fromStatus, string $toStatus, callable $callback): mixed
    {
        $graph = TransitionGraph::fromArray([
            'initial' => [DealClosingStatus::Open->value],
            DealClosingStatus::Open->value => [
                DealClosingStatus::Open->value,
                DealClosingStatus::ClosingApprovalPending->value,
                DealClosingStatus::Lost->value,
            ],
            DealClosingStatus::ClosingApprovalPending->value => [
                DealClosingStatus::Won->value,
                DealClosingStatus::Open->value,
                DealClosingStatus::Lost->value,
            ],
            DealClosingStatus::Won->value => [DealClosingStatus::Open->value],
            DealClosingStatus::Lost->value => [DealClosingStatus::Open->value],
        ]);
        $machine = new StateMachine(
            graph: $graph,
            sqlGuard: $this->sqlGuard,
            allowedTablesOrConnection: ['sales.deals'],
            connectionOrStateReader: null,
            stateReaderOrGucName: static fn (object $entity): string => (string) ($entity->status ?? ''),
            gucName: 'flexcrm.fsm_guard_token',
        );

        try {
            return $machine->fire((object) ['status' => $fromStatus], $toStatus, $callback);
        } catch (InvalidTransitionException) {
            throw SalesProblems::fromCode('invalid_stage_transition', 409, 'The requested deal state transition is unavailable.');
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function buildLifecycleEvent(string $eventType, string $orderingKey, array $payload): DomainEvent
    {
        $eventId = UuidV7::generate();
        $occurredAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return new class($eventId, $eventType, $occurredAt, $orderingKey, $payload) implements DomainEvent {
            /**
             * @param array<string, mixed> $payload
             */
            public function __construct(
                private readonly string $eventId,
                private readonly string $eventType,
                private readonly DateTimeImmutable $occurredAt,
                private readonly string $orderingKey,
                private readonly array $payload,
            ) {}

            public function eventId(): string
            {
                return $this->eventId;
            }

            public function eventType(): string
            {
                return $this->eventType;
            }

            public function schemaVersion(): int
            {
                return 1;
            }

            public function occurredAt(): DateTimeImmutable
            {
                return $this->occurredAt;
            }

            public function orderingKey(): string
            {
                return $this->orderingKey;
            }

            public function payload(): array
            {
                return $this->payload;
            }
        };
    }

    private function requireCompanyId(OperationContext $ctx): string
    {
        if ($ctx->activeCompanyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'sales.active_company_required',
                detail: 'Operation requires an active company scope.',
            );
        }

        return $ctx->activeCompanyId->value;
    }
}
