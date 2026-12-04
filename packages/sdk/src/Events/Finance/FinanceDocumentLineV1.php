<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Events\Finance;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class FinanceDocumentLineV1
{
    public const string QUANTITY_FIXED6_PATTERN = '/\A-?[0-9]{1,12}\.[0-9]{6}\z/';

    /**
     * Strictly zero floating-point values: monetary amounts in integer minor units,
     * quantities in exact fixed-scale decimal strings numeric(18,6).
     */
    public function __construct(
        public int $lineNo,
        public string $itemCode,
        public string $description,
        public string $okeiUnitCode,
        public string $quantityFixed6,
        public int $unitPriceNetMinor,
        public int $netMinor,
        public VatRateCode $vatRateCode,
        public int $vatMinor,
        public int $grossMinor,
        public ?string $costCenterCode = null,
        public ?string $analyticProjectRef = null,
    ) {
        if ($this->lineNo < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.invalid_line_number',
                detail: 'Finance document lineNo must be >= 1.',
                context: ['line_no' => $this->lineNo],
            );
        }

        if (trim($this->itemCode) === '' || trim($this->description) === '' || trim($this->okeiUnitCode) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.invalid_line_metadata',
                detail: 'Finance document line itemCode, description, and okeiUnitCode must be non-empty.',
                context: ['line_no' => $this->lineNo],
            );
        }

        if (preg_match(self::QUANTITY_FIXED6_PATTERN, $this->quantityFixed6) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.invalid_quantity_fixed6',
                detail: sprintf('Line %d quantityFixed6 "%s" must match ^-?[0-9]{1,12}\.[0-9]{6}$.', $this->lineNo, $this->quantityFixed6),
                context: ['line_no' => $this->lineNo],
            );
        }

        if ($this->grossMinor !== $this->netMinor + $this->vatMinor) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.document_totals_mismatch',
                detail: sprintf(
                    'Line %d grossMinor (%d) does not equal netMinor (%d) + vatMinor (%d).',
                    $this->lineNo,
                    $this->grossMinor,
                    $this->netMinor,
                    $this->vatMinor,
                ),
                context: [
                    'line_no' => $this->lineNo,
                    'net_minor' => $this->netMinor,
                    'vat_minor' => $this->vatMinor,
                    'gross_minor' => $this->grossMinor,
                ],
            );
        }
    }

    /**
     * @return array<string, int|string|null>
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'line_no' => $this->lineNo,
            'item_code' => $this->itemCode,
            'description' => $this->description,
            'okei_unit_code' => $this->okeiUnitCode,
            'quantity_fixed6' => $this->quantityFixed6,
            'unit_price_net_minor' => $this->unitPriceNetMinor,
            'net_minor' => $this->netMinor,
            'vat_rate_code' => $this->vatRateCode->value,
            'vat_minor' => $this->vatMinor,
            'gross_minor' => $this->grossMinor,
            'cost_center_code' => $this->costCenterCode,
            'analytic_project_ref' => $this->analyticProjectRef,
        ];
    }
}
