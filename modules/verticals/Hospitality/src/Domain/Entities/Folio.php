<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\Entities;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class Folio
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $reservationId,
        public string $folioNumber,
        public string $status,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public int $paidMinor,
        public string $currency,
        public ?string $financeOperationId,
        public ?DateTimeImmutable $closedAt,
        public DateTimeImmutable $createdAt,
    ) {
        if (! in_array($status, ['open', 'closed', 'voided'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_folio_status',
                detail: sprintf('Invalid folio status "%s".', $status),
            );
        }

        if ($this->totalGrossMinor !== $this->totalNetMinor + $this->totalVatMinor) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.folio_totals_mismatch',
                detail: sprintf(
                    'Folio gross (%d) does not equal net (%d) + vat (%d).',
                    $this->totalGrossMinor,
                    $this->totalNetMinor,
                    $this->totalVatMinor,
                ),
            );
        }
    }

    #[\NoDiscard]
    public function withAddedTotals(int $netMinor, int $vatMinor, int $grossMinor): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            reservationId: $this->reservationId,
            folioNumber: $this->folioNumber,
            status: $this->status,
            totalNetMinor: $this->totalNetMinor + $netMinor,
            totalVatMinor: $this->totalVatMinor + $vatMinor,
            totalGrossMinor: $this->totalGrossMinor + $grossMinor,
            paidMinor: $this->paidMinor,
            currency: $this->currency,
            financeOperationId: $this->financeOperationId,
            closedAt: $this->closedAt,
            createdAt: $this->createdAt,
        );
    }

    #[\NoDiscard]
    public function close(string $financeOperationId, DateTimeImmutable $closedAt, ?int $paidMinor = null): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            reservationId: $this->reservationId,
            folioNumber: $this->folioNumber,
            status: 'closed',
            totalNetMinor: $this->totalNetMinor,
            totalVatMinor: $this->totalVatMinor,
            totalGrossMinor: $this->totalGrossMinor,
            paidMinor: $paidMinor ?? $this->paidMinor,
            currency: $this->currency,
            financeOperationId: $financeOperationId,
            closedAt: $closedAt,
            createdAt: $this->createdAt,
        );
    }
}
