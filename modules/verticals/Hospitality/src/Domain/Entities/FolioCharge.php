<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\Entities;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class FolioCharge
{
    public const string QUANTITY_FIXED6_PATTERN = '/\A-?[0-9]{1,12}\.[0-9]{6}\z/';

    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $folioId,
        public string $chargeDate,
        public string $serviceCode,
        public string $description,
        public string $quantityFixed6,
        public int $unitPriceNetMinor,
        public int $netMinor,
        public string $vatRateCode,
        public int $vatMinor,
        public int $grossMinor,
        public string $createdBy,
        public DateTimeImmutable $createdAt,
    ) {
        if (preg_match(self::QUANTITY_FIXED6_PATTERN, $quantityFixed6) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_charge_quantity',
                detail: sprintf('Charge quantityFixed6 "%s" must match numeric(18,6).', $quantityFixed6),
            );
        }

        if ($this->grossMinor !== $this->netMinor + $this->vatMinor) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.charge_totals_mismatch',
                detail: sprintf(
                    'Charge gross (%d) does not equal net (%d) + vat (%d).',
                    $this->grossMinor,
                    $this->netMinor,
                    $this->vatMinor,
                ),
            );
        }
    }
}
