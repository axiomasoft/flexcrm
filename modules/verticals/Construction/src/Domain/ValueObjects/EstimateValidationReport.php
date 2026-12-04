<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\ValueObjects;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Events\Finance\VatRateCode;

/**
 * Deterministic validation verdict returned by `AgentHub::SmetaValidator` (421/pr in bwrap).
 */
final readonly class EstimateValidationReport
{
    public const array VALID_STATUSES = ['pending', 'passed', 'passed_with_warnings', 'failed'];

    /**
     * @param list<string> $warnings
     * @param list<string> $errors
     * @param list<array{
     *   section_code: string,
     *   line_no: int,
     *   normative_code: string,
     *   item_kind: string,
     *   name: string,
     *   okei_unit_code: string,
     *   unit_label: string,
     *   quantity: string,
     *   unit_price_net_minor: int,
     *   overhead_bps: int,
     *   profit_bps: int,
     *   line_net_minor: int,
     *   internal_unit_cost_minor: int
     * }> $normalizedItems
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $validation421PrStatus,
        public EstimateMethodology $methodology,
        public string $priceLevelQuarter,
        public int $totalDirectCostMinor,
        public int $totalOverheadMinor,
        public int $totalEstimatedProfitMinor,
        public int $totalNetMinor,
        public VatRateCode $vatRateCode,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public array $warnings = [],
        public array $errors = [],
        public array $normalizedItems = [],
        public array $metadata = [],
    ) {
        if (! in_array($this->validation421PrStatus, self::VALID_STATUSES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_validation_status',
                detail: sprintf('Unsupported 421/pr validation status "%s".', $this->validation421PrStatus),
            );
        }

        if ($this->totalGrossMinor !== $this->totalNetMinor + $this->totalVatMinor) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.estimate_totals_mismatch',
                detail: 'Estimate gross minor total must equal net minor plus VAT minor.',
            );
        }
    }

    #[\NoDiscard]
    public function isPassed(): bool
    {
        return $this->validation421PrStatus === 'passed'
            || $this->validation421PrStatus === 'passed_with_warnings';
    }

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toReportArray(): array
    {
        return [
            'status' => $this->validation421PrStatus,
            'methodology' => $this->methodology->value,
            'price_level_quarter' => $this->priceLevelQuarter,
            'total_direct_cost_minor' => $this->totalDirectCostMinor,
            'total_overhead_minor' => $this->totalOverheadMinor,
            'total_estimated_profit_minor' => $this->totalEstimatedProfitMinor,
            'total_net_minor' => $this->totalNetMinor,
            'vat_rate_code' => $this->vatRateCode->value,
            'total_vat_minor' => $this->totalVatMinor,
            'total_gross_minor' => $this->totalGrossMinor,
            'warnings' => $this->warnings,
            'errors' => $this->errors,
            'items_count' => count($this->normalizedItems),
            'metadata' => $this->metadata,
        ];
    }
}
