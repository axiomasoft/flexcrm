<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Services;

use Brick\Math\BigInteger;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AiMetering\Domain\Contracts\AiQuotaAccountRepository;
use InvalidArgumentException;

/**
 * `ControLLM` AI credit pack funding, 2-phase `reserve -> settle/release` quota service,
 * and pre-refund unconsumed balance verifier (`ADR-N22`, `ADR-N33`).
 *
 * Strictly zero floats (`Brick\Math\BigInteger`).
 *
 * @phpstan-import-type AiCreditBalanceRecord from AiQuotaAccountRepository
 * @phpstan-import-type AiCreditReservationRecord from AiQuotaAccountRepository
 */
final readonly class ControLlmMeteringService
{
    public const string DEFAULT_PACK_SLOT = 'pack:ai_credits_1m';
    public const int CREDITS_PER_1M_PACK = 1_000_000;
    public const int DEFAULT_RESERVATION_LEASE_SECONDS = 120;

    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private AiQuotaAccountRepository $accounts,
        private ?Closure $clock = null,
    ) {}

    /**
     * Credits `pack:ai_credits_1m` (`1 000 000` minor credits per pack) upon `Billium` payment settlement.
     *
     * @return AiCreditBalanceRecord
     */
    #[\NoDiscard]
    public function grantPackCredits(
        string $accountId,
        int $packQuantity,
        string $operationId,
        string $invoiceId,
        string $packSlotKey = self::DEFAULT_PACK_SLOT,
    ): array {
        if ($packQuantity <= 0) {
            throw new InvalidArgumentException('AI credit pack quantity must be strictly positive.');
        }

        $unitCredits = BigInteger::of(self::CREDITS_PER_1M_PACK);
        $totalCredits = $unitCredits->multipliedBy($packQuantity)->toInt();

        return $this->accounts->grantPackCredits(
            accountId: $accountId,
            packSlotKey: $packSlotKey,
            creditsMinor: $totalCredits,
            operationId: $operationId,
            invoiceId: $invoiceId,
        );
    }

    /**
     * Phase 1 (`reserve_v2`): reserves credits for `AgentRuntime` execution; throws
     * `402 ai_metering.insufficient_credits` when `available_minor < requestedCreditsMinor`.
     *
     * @return AiCreditReservationRecord
     */
    #[\NoDiscard]
    public function reserve(
        string $accountId,
        string $operationId,
        string $modelId,
        int $requestedCreditsMinor,
        ?string $reservationId = null,
    ): array {
        if ($requestedCreditsMinor <= 0) {
            throw new InvalidArgumentException('Requested reservation credits must be strictly positive.');
        }

        $now = $this->nowUtc();
        $leaseExpiresAt = $now->modify(sprintf('+%d seconds', self::DEFAULT_RESERVATION_LEASE_SECONDS));
        $resId = $reservationId ?? UuidV7::generate();

        $reserved = $this->accounts->reserve(
            accountId: $accountId,
            reservationId: $resId,
            operationId: $operationId,
            modelId: $modelId,
            creditsMinor: $requestedCreditsMinor,
            leaseExpiresAt: $leaseExpiresAt,
        );

        if ($reserved === null) {
            $balance = $this->accounts->getBalance($accountId);

            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'ai_metering.insufficient_credits',
                detail: 'Insufficient AI credits available for reservation.',
                context: [
                    'account_id' => $accountId,
                    'available_minor' => $balance['available_minor'],
                    'requested_minor' => $requestedCreditsMinor,
                ],
                httpStatusOverride: 402,
            );
        }

        return $reserved;
    }

    /**
     * Phase 2A (`capture_v2` / `settle`): captures actual used credits and returns unused reserved remainder to pool.
     *
     * @return AiCreditReservationRecord
     */
    #[\NoDiscard]
    public function settle(
        string $accountId,
        string $reservationId,
        string $operationId,
        int $capturedCreditsMinor,
        int $inputTokens = 0,
        int $outputTokens = 0,
        ?string $receiptSha256 = null,
    ): array {
        if ($capturedCreditsMinor < 0 || $inputTokens < 0 || $outputTokens < 0) {
            throw new InvalidArgumentException('Captured credits and token counts must be non-negative.');
        }

        $effectiveReceiptHash = $receiptSha256 ?? hash(
            'sha256',
            sprintf('%s:%s:%d:%d:%d', $reservationId, $operationId, $capturedCreditsMinor, $inputTokens, $outputTokens),
        );

        return $this->accounts->capture(
            accountId: $accountId,
            reservationId: $reservationId,
            operationId: $operationId,
            capturedCreditsMinor: $capturedCreditsMinor,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            receiptSha256: $effectiveReceiptHash,
        );
    }

    /**
     * Phase 2B (`release_v2`): releases held reservation back to available pool when model dispatch had no effect.
     *
     * @return AiCreditReservationRecord
     */
    #[\NoDiscard]
    public function release(
        string $accountId,
        string $reservationId,
        string $operationId,
        string $reason = 'cancelled_no_effect',
    ): array {
        return $this->accounts->release(
            accountId: $accountId,
            reservationId: $reservationId,
            operationId: $operationId,
            reason: $reason,
        );
    }

    /**
     * @return AiCreditBalanceRecord
     */
    #[\NoDiscard]
    public function getBalance(string $accountId): array
    {
        return $this->accounts->getBalance($accountId);
    }

    /**
     * Verifies unconsumed credit balance prior to `IssueRefundWithFreeze`.
     */
    public function verifyUnconsumedBalanceForRefund(string $accountId, int $refundCreditsMinor): bool
    {
        if ($refundCreditsMinor <= 0) {
            return true;
        }

        return $this->accounts->hasUnconsumedBalanceForRefund($accountId, $refundCreditsMinor);
    }

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
