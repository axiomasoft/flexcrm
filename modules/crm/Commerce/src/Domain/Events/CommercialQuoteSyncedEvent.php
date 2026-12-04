<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Events;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Identifiers\UuidV7;

/**
 * Outbox domain event `commerce.quote.synced.v1` consumed by `Sales\SyncDealQuoteSnapshotAction`
 * to update `sales.deal_quote_snapshots`.
 */
final readonly class CommercialQuoteSyncedEvent implements DomainEvent
{
    public const string EVENT_TYPE = 'commerce.quote.synced.v1';

    private string $eventId;

    private DateTimeImmutable $occurredAt;

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    public function __construct(
        public string $accountId,
        public string $companyId,
        public string $dealId,
        public string $commerceQuoteId,
        public int $quoteVersion,
        public string $shipmentTaxDate,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public string $currency = 'RUB',
        public array $lines = [],
        ?string $eventId = null,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        $this->eventId = $eventId ?? UuidV7::generate();
        $this->occurredAt = ($occurredAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
    }

    public function eventId(): string
    {
        return $this->eventId;
    }

    public function eventType(): string
    {
        return self::EVENT_TYPE;
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function orderingKey(): string
    {
        return 'commerce:quote:'.$this->commerceQuoteId;
    }

    public function payload(): array
    {
        $snapshotPayload = json_encode([
            'quote_id' => $this->commerceQuoteId,
            'deal_id' => $this->dealId,
            'quote_version' => $this->quoteVersion,
            'shipment_tax_date' => $this->shipmentTaxDate,
            'total_net_minor' => $this->totalNetMinor,
            'total_vat_minor' => $this->totalVatMinor,
            'total_gross_minor' => $this->totalGrossMinor,
            'currency' => $this->currency,
            'lines' => $this->lines,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'account_id' => $this->accountId,
            'company_id' => $this->companyId,
            'deal_id' => $this->dealId,
            'commerce_quote_id' => $this->commerceQuoteId,
            'quote_version' => $this->quoteVersion,
            'shipment_tax_date' => $this->shipmentTaxDate,
            'total_net_minor' => $this->totalNetMinor,
            'total_vat_minor' => $this->totalVatMinor,
            'total_gross_minor' => $this->totalGrossMinor,
            'currency' => $this->currency,
            'snapshot_json' => $snapshotPayload,
            'synced_at' => $this->occurredAt->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
