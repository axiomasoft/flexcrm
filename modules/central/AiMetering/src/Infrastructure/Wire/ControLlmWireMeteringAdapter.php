<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Infrastructure\Wire;

use Closure;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireDeadlineClass;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexCrm\Modules\AiMetering\Application\Services\ControLlmMeteringService;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use Illuminate\Database\ConnectionInterface;

/**
 * Signed Wire / in-process financial barrier adapter for `ControLLM` (`ADR-N33`, `CF-10`, `CF-14`, `S03`, `S04`).
 *
 * Enforces:
 * - `S04`: Refuses execution inside open DB transactions (`Tx0` strictly required).
 * - `S03` / `CF-14`: Respects parent `WireDeadlineBudget` (`>= 201ms` caller reserve) and consumes `#[\NoDiscard]` receipts.
 * - Supports 2-phase `reserve-v2`, `capture-v2`, `release-v2`, and pre-refund balance verification.
 */
final readonly class ControLlmWireMeteringAdapter
{
    public const string WIRE_PREFIX = '/internal/v1/ai-metering/';

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface)|null $txGuardConnection
     */
    public function __construct(
        private ControLlmMeteringService $service,
        private ?WireClient $wireClient = null,
        private ConnectionInterface|Closure|null $txGuardConnection = null,
    ) {}

    /**
     * Executes `reserve-v2` strictly in `Tx0`.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function reserveV2(
        string $accountId,
        string $operationId,
        string $modelId,
        int $requestedCreditsMinor,
        ?WireContext $wireContext = null,
        ?WireDeadlineBudget $budget = null,
    ): array {
        $this->assertOutsideTransaction();

        if ($this->wireClient !== null && $wireContext !== null) {
            $payloadJson = json_encode([
                'account_id' => $accountId,
                'attempt_key' => $operationId,
                'model' => $modelId,
                'requested_credits_minor' => $requestedCreditsMinor,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

            $receipt = $this->wireClient->call(
                operation: new WireOperation('cp.ai_metering.reserve_v2', 'POST', self::WIRE_PREFIX.'reserve-v2'),
                context: $wireContext,
                operationId: $operationId,
                idempotencyKey: 'cllm-reserve:'.$operationId,
                json: $payloadJson,
                class: WireDeadlineClass::Standard,
                budget: $budget,
            );

            return [
                'wire_status' => $receipt->status,
                'replayed' => $receipt->replayed,
                'body' => $receipt->body,
            ];
        }

        return $this->service->reserve(
            accountId: $accountId,
            operationId: $operationId,
            modelId: $modelId,
            requestedCreditsMinor: $requestedCreditsMinor,
        );
    }

    /**
     * Executes `capture-v2` strictly in `Tx0`.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function captureV2(
        string $accountId,
        string $reservationId,
        string $operationId,
        int $capturedCreditsMinor,
        int $inputTokens = 0,
        int $outputTokens = 0,
        ?string $receiptSha256 = null,
    ): array {
        $this->assertOutsideTransaction();

        return $this->service->settle(
            accountId: $accountId,
            reservationId: $reservationId,
            operationId: $operationId,
            capturedCreditsMinor: $capturedCreditsMinor,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            receiptSha256: $receiptSha256,
        );
    }

    /**
     * Executes `release-v2` strictly in `Tx0`.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function releaseV2(
        string $accountId,
        string $reservationId,
        string $operationId,
        string $reason = 'cancelled_no_effect',
    ): array {
        $this->assertOutsideTransaction();

        return $this->service->release(
            accountId: $accountId,
            reservationId: $reservationId,
            operationId: $operationId,
            reason: $reason,
        );
    }

    public function verifyRefundableCredits(string $accountId, int $refundCreditsMinor): bool
    {
        $this->assertOutsideTransaction();

        return $this->service->verifyUnconsumedBalanceForRefund($accountId, $refundCreditsMinor);
    }

    private function assertOutsideTransaction(): void
    {
        if ($this->txGuardConnection === null) {
            return;
        }

        $db = $this->txGuardConnection instanceof Closure
            ? ($this->txGuardConnection)()
            : $this->txGuardConnection;

        if ($db->transactionLevel() > 0) {
            throw AiMeteringProblems::wireInsideTransaction();
        }
    }
}
