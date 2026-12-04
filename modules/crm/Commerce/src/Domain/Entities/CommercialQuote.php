<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Entities;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals;

/**
 * Commercial B2B quote (`commerce.quotes`) with locked rational VAT lines and OCC version.
 */
final readonly class CommercialQuote
{
    public const array ALLOWED_STATUSES = [
        'draft',
        'staged',
        'submitted',
        'approved',
        'converted',
        'cancelled',
    ];

    /**
     * @param  list<QuoteLineItem>  $lines
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public ?string $dealId,
        public string $quoteNumber,
        public string $status,
        public string $shipmentTaxDate,
        public string $currency,
        public MoneyLineTotals $totals,
        public array $lines = [],
        public ?string $commerzQuoteRef = null,
        public int $version = 1,
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
        if (! in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid',
                detail: sprintf('Unsupported commercial quote status "%s".', $status),
            );
        }

        if ($version < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid',
                detail: 'Quote version must be >= 1.',
            );
        }

        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $shipmentTaxDate);
        if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $shipmentTaxDate) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: sprintf('Invalid quote shipment_tax_date "%s".', $shipmentTaxDate),
            );
        }
    }

    /**
     * @param  list<QuoteLineItem>  $lines
     */
    #[\NoDiscard]
    public function withRecalculatedLines(array $lines, MoneyLineTotals $totals, ?string $shipmentTaxDate = null): self
    {
        if (in_array($this->status, ['converted', 'cancelled'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'commerce.quote_locked',
                detail: sprintf('Cannot modify quote "%s" in terminal status "%s".', $this->id, $this->status),
            );
        }

        return new self(
            id: $this->id,
            companyId: $this->companyId,
            dealId: $this->dealId,
            quoteNumber: $this->quoteNumber,
            status: $this->status === 'draft' ? 'staged' : $this->status,
            shipmentTaxDate: $shipmentTaxDate ?? $this->shipmentTaxDate,
            currency: $totals->currency,
            totals: $totals,
            lines: $lines,
            commerzQuoteRef: $this->commerzQuoteRef,
            version: $this->version + 1,
            createdAt: $this->createdAt,
            updatedAt: gmdate('Y-m-d\TH:i:s\Z'),
        );
    }

    #[\NoDiscard]
    public function markSubmitted(): self
    {
        if (! in_array($this->status, ['draft', 'staged'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'commerce.invalid_quote_transition',
                detail: sprintf('Quote "%s" in status "%s" cannot be submitted for approval.', $this->id, $this->status),
            );
        }

        return new self(
            id: $this->id,
            companyId: $this->companyId,
            dealId: $this->dealId,
            quoteNumber: $this->quoteNumber,
            status: 'submitted',
            shipmentTaxDate: $this->shipmentTaxDate,
            currency: $this->currency,
            totals: $this->totals,
            lines: $this->lines,
            commerzQuoteRef: $this->commerzQuoteRef,
            version: $this->version + 1,
            createdAt: $this->createdAt,
            updatedAt: gmdate('Y-m-d\TH:i:s\Z'),
        );
    }

    #[\NoDiscard]
    public function markConverted(): self
    {
        if (in_array($this->status, ['cancelled', 'converted'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'commerce.quote_already_converted',
                detail: sprintf('Quote "%s" in status "%s" cannot be converted.', $this->id, $this->status),
            );
        }

        return new self(
            id: $this->id,
            companyId: $this->companyId,
            dealId: $this->dealId,
            quoteNumber: $this->quoteNumber,
            status: 'converted',
            shipmentTaxDate: $this->shipmentTaxDate,
            currency: $this->currency,
            totals: $this->totals,
            lines: $this->lines,
            commerzQuoteRef: $this->commerzQuoteRef,
            version: $this->version + 1,
            createdAt: $this->createdAt,
            updatedAt: gmdate('Y-m-d\TH:i:s\Z'),
        );
    }
}
