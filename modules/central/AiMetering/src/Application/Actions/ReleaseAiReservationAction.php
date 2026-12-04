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

final readonly class ReleaseAiReservationInput
{
    public function __construct(
        public string $reservationId,
        public string $reason = 'cancelled_no_effect',
    ) {}
}

final readonly class ReleaseAiReservationOutput
{
    public function __construct(
        public string $reservationId,
        public string $state,
        public int $releasedMinor,
        public string $updatedAt,
    ) {}
}

#[Operation(
    id: 'ai_metering.reservations.release',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Release a held AI credit reservation back to available pool on no-effect cancellation.',
)]
#[ExposeWire(
    path: '/internal/v1/central/ai-metering/release',
    allowedCallers: ['ai', 'central'],
    mutation: true,
    method: HttpMethod::POST,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[RequiresPermission('wire.central.ai_metering')]
final readonly class ReleaseAiReservationAction
{
    public const int MIN_RECEIVER_BUDGET_MS = 151;

    public function __construct(
        private ControLlmMeteringService $metering,
    ) {}

    #[\NoDiscard]
    public function execute(ReleaseAiReservationInput $in, OperationContext $ctx): ReleaseAiReservationOutput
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

        $record = $this->metering->release(
            accountId: $ctx->accountId->value,
            reservationId: $in->reservationId,
            operationId: $ctx->operationId->value,
            reason: $in->reason,
        );

        return new ReleaseAiReservationOutput(
            reservationId: $record['id'],
            state: $record['state'],
            releasedMinor: $record['reserved_minor'],
            updatedAt: $record['updated_at'],
        );
    }
}
