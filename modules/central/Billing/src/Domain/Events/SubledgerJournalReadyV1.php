<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Events;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Outbox domain event `billing.subledger.journal_ready.v1` (`ADR-N22`, `ADR-N24`, `CF-22`, `S04`, `S05`, `S06`).
 *
 * Separates `ratable_over_period` deferred-revenue lines (account 98 / 62.02 -> 90.01) from
 * `upon_consumption` usage-pack lines (`pack:ai_credits_1m`) for downstream `iFina` (`aifina`) reconciliation
 * with strictly integer minor units (zero floats).
 *
 * @phpstan-type SubledgerJournalLine array{
 *     line_key: string,
 *     slot_key: string,
 *     revenue_recognition: string,
 *     tax_category: string,
 *     tax_regime: string,
 *     vat_rate_percent: int,
 *     net_minor: int,
 *     vat_minor: int,
 *     gross_minor: int,
 *     seller_ref: string
 * }
 */
final readonly class SubledgerJournalReadyV1
{
    public const string EVENT_NAME = 'billing.subledger.journal_ready.v1';
    public const int SCHEMA_VERSION = 1;

    public DateTimeImmutable $occurredAt;

    /**
     * @param list<SubledgerJournalLine> $ratableOverPeriodLines
     * @param list<SubledgerJournalLine> $uponConsumptionLines
     */
    public function __construct(
        public string $eventId,
        public string $accountId,
        public string $sellerRef,
        public string $environment,
        public string $invoiceId,
        public string $operationId,
        public string $currency,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public array $ratableOverPeriodLines,
        public array $uponConsumptionLines,
        public string $documentType,
        DateTimeImmutable $occurredAt,
    ) {
        if ($this->eventId === '' || $this->accountId === '' || $this->invoiceId === '' || $this->operationId === '') {
            throw new InvalidArgumentException('SubledgerJournalReadyV1 requires non-empty eventId, accountId, invoiceId, and operationId.');
        }
        if ($this->totalNetMinor + $this->totalVatMinor !== $this->totalGrossMinor) {
            throw new InvalidArgumentException('SubledgerJournalReadyV1 zero-drift invariant violated: totalNetMinor + totalVatMinor !== totalGrossMinor.');
        }

        $this->occurredAt = $occurredAt->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Canonical RFC 8785 JCS-compatible payload (zero floats).
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'account_id' => $this->accountId,
            'currency' => $this->currency,
            'document_type' => $this->documentType,
            'environment' => $this->environment,
            'event_id' => $this->eventId,
            'event_type' => self::EVENT_NAME,
            'invoice_id' => $this->invoiceId,
            'occurred_at' => $this->occurredAt->format('Y-m-d\TH:i:s.u\Z'),
            'operation_id' => $this->operationId,
            'ratable_over_period_lines' => $this->ratableOverPeriodLines,
            'schema_version' => self::SCHEMA_VERSION,
            'seller_ref' => $this->sellerRef,
            'total_gross_minor' => $this->totalGrossMinor,
            'total_net_minor' => $this->totalNetMinor,
            'total_vat_minor' => $this->totalVatMinor,
            'upon_consumption_lines' => $this->uponConsumptionLines,
        ];
    }
}
