<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Services;

use FlexCrm\Modules\Commerce\Domain\Entities\CommercialQuote;
use FlexCrm\Modules\Commerce\Domain\Entities\QuoteLineItem;
use FlexCrm\Modules\Commerce\Domain\Events\CommercialQuoteSyncedEvent;
use FlexCrm\Modules\Commerce\Infrastructure\Outbox\CommerceOutboxPublisher;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Builds and publishes `CommercialQuoteSyncedEvent` (`commerce.quote.synced.v1`)
 * so `Sales\SyncDealQuoteSnapshotAction` updates `sales.deal_quote_snapshots`.
 */
final readonly class DealQuoteSnapshotSyncService
{
    public function __construct(
        private ?CommerceOutboxPublisher $outbox = null,
    ) {}

    #[\NoDiscard]
    public function buildSyncEvent(CommercialQuote $quote, OperationContext $ctx): CommercialQuoteSyncedEvent
    {
        $dealId = $quote->dealId ?? '';
        $snapshotLines = array_map(
            static fn (QuoteLineItem $item): array => $item->toSnapshotArray(),
            $quote->lines,
        );

        return new CommercialQuoteSyncedEvent(
            accountId: $ctx->accountId->value,
            companyId: $quote->companyId,
            dealId: $dealId,
            commerceQuoteId: $quote->id,
            quoteVersion: $quote->version,
            shipmentTaxDate: $quote->shipmentTaxDate,
            totalNetMinor: $quote->totals->netMinor,
            totalVatMinor: $quote->totals->vatMinor,
            totalGrossMinor: $quote->totals->grossMinor,
            currency: $quote->currency,
            lines: $snapshotLines,
        );
    }

    /**
     * Publishes `commerce.quote.synced.v1` when the quote is bound to a Sales deal.
     */
    #[\NoDiscard]
    public function syncToDeal(CommercialQuote $quote, OperationContext $ctx): ?CommercialQuoteSyncedEvent
    {
        if ($quote->dealId === null || trim($quote->dealId) === '') {
            return null;
        }

        $event = $this->buildSyncEvent($quote, $ctx);
        if ($this->outbox !== null) {
            $_receipt = $this->outbox->publishDomainEvent(
                event: $event,
                ctx: $ctx,
                consumers: ['sales.quote_snapshot_sync'],
                revision: $quote->version,
            );
        }

        return $event;
    }
}
