<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Contracts;

use DateTimeImmutable;

/**
 * Exact rational tariff price calculator contract (`ADR-N22`, `CF-04`, `S05` §5.1).
 *
 * Implementations execute strictly on `Brick\Math\BigRational` -> `Brick\Math\BigInteger`
 * with zero floats (`NoFloatInBillingRule`).
 */
interface TariffPriceCalculator
{
    /**
     * Computes a deterministic `TariffQuoteBreakdown` (and persists a 15-minute locked quote
     * in `entitlements.cp_pricing_quotes` when `lockQuote = true`).
     *
     * @param object|array<string, mixed> $request `TariffQuoteRequest` or canonical request array
     */
    #[\NoDiscard]
    public function calculate(object|array $request): object;

    /**
     * Atomically consumes a 15-minute locked quote iff `status = 'locked'`, `expires_at > now()`,
     * `quote_jcs_hash` matches, and `base_revision_id` matches the current account revision;
     * otherwise throws `DomainProblem('billing.pricing_quote_expired_or_stale')` (HTTP 409).
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function consumeLockedQuote(
        string $accountId,
        string $quoteId,
        string $expectedJcsHash,
        ?string $currentBaseRevisionId,
        ?string $consumedInvoiceId = null,
        ?DateTimeImmutable $now = null,
    ): array;
}
