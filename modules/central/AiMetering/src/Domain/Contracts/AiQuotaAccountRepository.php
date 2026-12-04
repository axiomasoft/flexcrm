<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Domain\Contracts;

use DateTimeImmutable;

/**
 * Persistence and quota accounting contract for `ai_metering.*` (`ADR-N33`, `CF-04`).
 *
 * Tracks `pack:ai_credits_1m` grants, 2-phase reservations (`reserve_v2` -> `capture_v2` / `release_v2`),
 * and unconsumed credit balances required prior to `IssueRefundWithFreeze`.
 *
 * @phpstan-type AiCreditBalanceRecord array{
 *     account_id: string,
 *     granted_minor: int,
 *     reserved_minor: int,
 *     captured_minor: int,
 *     available_minor: int,
 *     updated_at: string
 * }
 * @phpstan-type AiCreditReservationRecord array{
 *     id: string,
 *     account_id: string,
 *     operation_id: string,
 *     model_id: string,
 *     state: string,
 *     reserved_minor: int,
 *     captured_minor: int,
 *     input_tokens: int,
 *     output_tokens: int,
 *     receipt_sha256: ?string,
 *     lease_expires_at: string,
 *     updated_at: string
 * }
 */
interface AiQuotaAccountRepository
{
    /**
     * @return AiCreditBalanceRecord
     */
    public function getBalance(string $accountId): array;

    /**
     * Credits `pack:ai_credits_*` minor units idempotently by `operationId` upon `Billium` settlement.
     *
     * @return AiCreditBalanceRecord
     */
    public function grantPackCredits(
        string $accountId,
        string $packSlotKey,
        int $creditsMinor,
        string $operationId,
        string $invoiceId,
    ): array;

    /**
     * Phase 1 (`reserve_v2`): atomically reserves `creditsMinor` iff `available_minor >= creditsMinor`.
     * Returns `null` when insufficient credits are available (service projects `402 ai_metering.insufficient_credits`).
     *
     * @return AiCreditReservationRecord|null
     */
    public function reserve(
        string $accountId,
        string $reservationId,
        string $operationId,
        string $modelId,
        int $creditsMinor,
        DateTimeImmutable $leaseExpiresAt,
    ): ?array;

    /**
     * Phase 2A (`capture_v2`): settles `capturedCreditsMinor` (`<= reserved_minor`), releasing unused remainder
     * back to `available_minor` and recording the usage receipt.
     *
     * @return AiCreditReservationRecord
     */
    public function capture(
        string $accountId,
        string $reservationId,
        string $operationId,
        int $capturedCreditsMinor,
        int $inputTokens,
        int $outputTokens,
        string $receiptSha256,
    ): array;

    /**
     * Phase 2B (`release_v2`): releases 100% of `reserved_minor` back to `available_minor`.
     *
     * @return AiCreditReservationRecord
     */
    public function release(
        string $accountId,
        string $reservationId,
        string $operationId,
        string $reason = 'cancelled_no_effect',
    ): array;

    /**
     * Verifies whether unconsumed remaining balance (`available_minor`) covers a requested pack refund.
     */
    public function hasUnconsumedBalanceForRefund(string $accountId, int $requiredCreditsMinor): bool;
}
