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

final readonly class SettleAiUsageInput
{
    public function __construct(
        public string $reservationId,
        public int $capturedCreditsMinor,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public ?string $receiptSha256 = null,
    ) {}
}

final readonly class SettleAiUsageOutput
{
    public function __construct(
        public string $reservationId,
        public string $state,
        public int $reservedMinor,
        public int $capturedMinor,
        public int $inputTokens,
        public int $outputTokens,
        public ?string $receiptSha256,
        public string $updatedAt,
    ) {}
}

#[Operation(
    id: 'ai_metering.reservations.settle',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Capture actual AI token usage credits and release unused reservation remainder.',
)]
#[ExposeWire(
    path: '/internal/v1/central/ai-metering/settle',
    allowedCallers: ['ai', 'central'],
    mutation: true,
    method: HttpMethod::POST,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[RequiresPermission('wire.central.ai_metering')]
final readonly class SettleAiUsageAction
{
    public const int MIN_RECEIVER_BUDGET_MS = 151;

    public function __construct(
        private ControLlmMeteringService $metering,
    ) {}

    #[\NoDiscard]
    public function execute(SettleAiUsageInput $in, OperationContext $ctx): SettleAiUsageOutput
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

        $record = $this->metering->settle(
            accountId: $ctx->accountId->value,
            reservationId: $in->reservationId,
            operationId: $ctx->operationId->value,
            capturedCreditsMinor: $in->capturedCreditsMinor,
            inputTokens: $in->inputTokens,
            outputTokens: $in->outputTokens,
            receiptSha256: $in->receiptSha256,
        );

        return new SettleAiUsageOutput(
            reservationId: $record['id'],
            state: $record['state'],
            reservedMinor: $record['reserved_minor'],
            capturedMinor: $record['captured_minor'],
            inputTokens: $record['input_tokens'],
            outputTokens: $record['output_tokens'],
            receiptSha256: $record['receipt_sha256'],
            updatedAt: $record['updated_at'],
        );
    }
}
