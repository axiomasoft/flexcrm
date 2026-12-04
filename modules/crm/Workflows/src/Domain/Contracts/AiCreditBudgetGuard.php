<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Contracts;

/**
 * Two-phase AI credit reservation and daily cap guard backed by `ControLLM`.
 */
interface AiCreditBudgetGuard
{
    /**
     * @return array{reserved: bool, reservation_id: ?string, reason: ?string}
     */
    #[\NoDiscard]
    public function reserve(
        string $accountId,
        string $companyId,
        string $runId,
        int $requestedCredits,
        int $maxPerRun,
        int $dailyCap,
    ): array;

    public function settle(string $reservationId, int $consumedCredits): void;

    public function release(string $reservationId): void;
}
