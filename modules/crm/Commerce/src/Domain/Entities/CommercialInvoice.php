<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Entities;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals;

/**
 * Commercial invoice (`commerce.invoices`) bound to a Vaulter/Typst PDF file node ID.
 */
final readonly class CommercialInvoice
{
    public const array ALLOWED_STATUSES = [
        'draft',
        'issued',
        'paid',
        'cancelled',
    ];

    public function __construct(
        public string $id,
        public string $companyId,
        public string $orderId,
        public string $invoiceNumber,
        public string $status,
        public string $shipmentTaxDate,
        public string $currency,
        public MoneyLineTotals $totals,
        public ?string $pdfFileNodeId = null,
        public ?string $issuedAt = null,
        public string $createdAt = '',
    ) {
        if (! in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid',
                detail: sprintf('Unsupported commercial invoice status "%s".', $status),
            );
        }

        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $shipmentTaxDate);
        if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $shipmentTaxDate) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: sprintf('Invalid invoice shipment_tax_date "%s".', $shipmentTaxDate),
            );
        }
    }

    #[\NoDiscard]
    public function withPdfNode(string $pdfFileNodeId, string $issuedAt): self
    {
        return new self(
            id: $this->id,
            companyId: $this->companyId,
            orderId: $this->orderId,
            invoiceNumber: $this->invoiceNumber,
            status: 'issued',
            shipmentTaxDate: $this->shipmentTaxDate,
            currency: $this->currency,
            totals: $this->totals,
            pdfFileNodeId: $pdfFileNodeId,
            issuedAt: $issuedAt,
            createdAt: $this->createdAt,
        );
    }
}
