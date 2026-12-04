<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AiMetering\Application\Services\ControLlmMeteringService;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ReserveAiCreditsInput
{
    public function __construct(
        public string $modelId,
        public int $requestedCreditsMinor,
        public ?string $reservationId = null,
    ) {}
}

final readonly class ReserveAiCreditsOutput
{
    public function __construct(
        public string $reservationId,
        public string $modelId,
        public string $state,
        public int $reservedMinor,
        public string $leaseExpiresAt,
        public string $updatedAt,
    ) {}
}

#[Operation(
    id: 'ai_metering.reservations.reserve',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Reserve AI credits prior to LLM dispatch with 402 insufficient_credits enforcement.',
)]
#[ExposeWire(
    path: '/internal/v1/central/ai-metering/reserve',
    allowedCallers: ['ai', 'central'],
    mutation: true,
    method: HttpMethod::POST,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[RequiresPermission('wire.central.ai_metering')]
final readonly class ReserveAiCreditsAction
{
    public const int MIN_RECEIVER_BUDGET_MS = 151;

    public function __construct(
        private ControLlmMeteringService $metering,
    ) {}

    #[\NoDiscard]
    public function execute(ReserveAiCreditsInput $in, OperationContext $ctx): ReserveAiCreditsOutput
    {
        $remainingMs = intdiv($ctx->deadlineMonotonicNs - hrtime(true), 1_000_000);
        if ($remainingMs < self::MIN_RECEIVER_BUDGET_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'protocol.deadline_exceeded',
                detail: sprintf('Wire receiver deadline budget %dms is below %dms.', max(0, $remainingMs), self::MIN_RECEIVER_BUDGET_MS),
                context: ['remaining_ms' => max(0, $remainingMs)],
                retryable: true,
                httpStatusOverride: 504,
            );
        }

        $record = $this->metering->reserve(
            accountId: $ctx->accountId->value,
            operationId: $ctx->operationId->value,
            modelId: $in->modelId,
            requestedCreditsMinor: $in->requestedCreditsMinor,
            reservationId: $in->reservationId,
        );

        return new ReserveAiCreditsOutput(
            reservationId: $record['id'],
            modelId: $record['model_id'],
            state: $record['state'],
            reservedMinor: $record['reserved_minor'],
            leaseExpiresAt: $record['lease_expires_at'],
            updatedAt: $record['updated_at'],
        );
    }
}
