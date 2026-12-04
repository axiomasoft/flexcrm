<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Contracts;

use DateTimeImmutable;

/**
 * Persistence contract for 15-minute locked pricing quotes in `entitlements.cp_pricing_quotes` (`ADR-N22`, `CF-04`).
 *
 * @phpstan-type PricingQuoteRecord array{
 *     id: string,
 *     account_id: string,
 *     catalog_version_id: ?string,
 *     base_revision_id: ?string,
 *     quote_jcs_hash: string,
 *     currency: string,
 *     billing_cycle: string,
 *     tax_regime: string,
 *     status: string,
 *     proration_anchor_at: ?string,
 *     effective_at: string,
 *     subtotal_net_minor: int,
 *     discount_minor: int,
 *     proration_net_minor: int,
 *     total_net_minor: int,
 *     vat_minor: int,
 *     total_vat_minor: int,
 *     total_gross_minor: int,
 *     total_payable_minor: int,
 *     payload: array<string, mixed>,
 *     request_payload: array<string, mixed>,
 *     breakdown_payload: array<string, mixed>,
 *     expires_at: string,
 *     consumed_at: ?string,
 *     consumed_invoice_id: ?string,
 *     created_at: string
 * }
 */
interface PricingQuoteRepository
{
    /**
     * Persists a new `locked` quote with 15-minute TTL (`expires_at = now + 15 minutes`).
     *
     * @param array<string, mixed> $quote
     * @return PricingQuoteRecord
     */
    public function lockQuote(array $quote): array;

    /**
     * @return PricingQuoteRecord|null
     */
    public function findById(string $accountId, string $quoteId): ?array;

    /**
     * Atomically transitions a locked quote to `consumed` iff:
     * - `status = 'locked'`
     * - `expires_at > $now`
     * - `quote_jcs_hash = $expectedJcsHash`
     * - `base_revision_id IS NOT DISTINCT FROM $currentBaseRevisionId`
     *
     * Returns `null` when expired, already consumed/voided, hash-mismatched, or stale revision.
     *
     * @return PricingQuoteRecord|null
     */
    public function consumeAtomically(
        string $accountId,
        string $quoteId,
        string $expectedJcsHash,
        ?string $currentBaseRevisionId,
        DateTimeImmutable $now,
        ?string $consumedInvoiceId = null,
    ): ?array;

    public function voidQuote(string $accountId, string $quoteId): void;
}
