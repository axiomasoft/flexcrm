<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Events;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Identifiers\UuidV7;

/**
 * Outbox domain event `core.finance.document_ready.v1` published after order/invoice issuance
 * and Typst PDF generation for downstream verticals (Accounting) and `iFina` (`aifina`).
 */
final readonly class CommercialDocumentPostedEvent implements DomainEvent
{
    public const string EVENT_TYPE = 'core.finance.document_ready.v1';

    private string $eventId;

    private DateTimeImmutable $occurredAt;

    public function __construct(
        public string $accountId,
        public string $companyId,
        public string $documentKind,
        public string $documentId,
        public string $documentNumber,
        public string $orderId,
        public ?string $quoteId,
        public ?string $dealId,
        public string $shipmentTaxDate,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public string $currency = 'RUB',
        public ?string $pdfFileNodeId = null,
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
        return 'commerce:document:'.$this->documentId;
    }

    public function payload(): array
    {
        return [
            'account_id' => $this->accountId,
            'company_id' => $this->companyId,
            'document_kind' => $this->documentKind,
            'document_id' => $this->documentId,
            'document_number' => $this->documentNumber,
            'order_id' => $this->orderId,
            'quote_id' => $this->quoteId,
            'deal_id' => $this->dealId,
            'shipment_tax_date' => $this->shipmentTaxDate,
            'total_net_minor' => $this->totalNetMinor,
            'total_vat_minor' => $this->totalVatMinor,
            'total_gross_minor' => $this->totalGrossMinor,
            'currency' => $this->currency,
            'pdf_file_node_id' => $this->pdfFileNodeId,
            'posted_at' => $this->occurredAt->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
