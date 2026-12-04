<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Entities;

use DateTimeImmutable;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\EstimateMethodology;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\EstimateValidationReport;

final readonly class Estimate
{
    public const array STATUSES = ['draft', 'validating', 'validation_failed', 'approved', 'superseded', 'archived'];

    /**
     * @param array<string, mixed> $validationReportJson
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $siteId,
        public string $estimateNumber,
        public int $revisionNo,
        public string $title,
        public EstimateMethodology $methodology,
        public string $priceLevelQuarter,
        public string $status,
        public string $validation421PrStatus,
        public array $validationReportJson,
        public ?DateTimeImmutable $validatedAt,
        public ?string $sourceFileId,
        public int $totalDirectCostMinor,
        public int $totalOverheadMinor,
        public int $totalEstimatedProfitMinor,
        public int $totalNetMinor,
        public VatRateCode $vatRateCode,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public int $internalMarginMinor,
        public string $currency,
        public string $createdBy,
        public ?string $approvedBy,
        public ?DateTimeImmutable $approvedAt,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}

    #[\NoDiscard]
    public function withValidationResult(EstimateValidationReport $report, DateTimeImmutable $validatedAt): self
    {
        $nextStatus = $report->isPassed() ? $this->status : 'validation_failed';
        if ($nextStatus === 'validating' || $nextStatus === 'validation_failed') {
            $nextStatus = $report->isPassed() ? 'draft' : 'validation_failed';
        }

        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            siteId: $this->siteId,
            estimateNumber: $this->estimateNumber,
            revisionNo: $this->revisionNo,
            title: $this->title,
            methodology: $report->methodology,
            priceLevelQuarter: $report->priceLevelQuarter,
            status: $nextStatus,
            validation421PrStatus: $report->validation421PrStatus,
            validationReportJson: $report->toReportArray(),
            validatedAt: $validatedAt,
            sourceFileId: $this->sourceFileId,
            totalDirectCostMinor: $report->totalDirectCostMinor,
            totalOverheadMinor: $report->totalOverheadMinor,
            totalEstimatedProfitMinor: $report->totalEstimatedProfitMinor,
            totalNetMinor: $report->totalNetMinor,
            vatRateCode: $report->vatRateCode,
            totalVatMinor: $report->totalVatMinor,
            totalGrossMinor: $report->totalGrossMinor,
            internalMarginMinor: $this->internalMarginMinor,
            currency: $this->currency,
            createdBy: $this->createdBy,
            approvedBy: $this->approvedBy,
            approvedAt: $this->approvedAt,
            createdAt: $this->createdAt,
            updatedAt: $validatedAt,
        );
    }

    #[\NoDiscard]
    public function approve(string $approvedBy, DateTimeImmutable $approvedAt): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            siteId: $this->siteId,
            estimateNumber: $this->estimateNumber,
            revisionNo: $this->revisionNo,
            title: $this->title,
            methodology: $this->methodology,
            priceLevelQuarter: $this->priceLevelQuarter,
            status: 'approved',
            validation421PrStatus: $this->validation421PrStatus,
            validationReportJson: $this->validationReportJson,
            validatedAt: $this->validatedAt,
            sourceFileId: $this->sourceFileId,
            totalDirectCostMinor: $this->totalDirectCostMinor,
            totalOverheadMinor: $this->totalOverheadMinor,
            totalEstimatedProfitMinor: $this->totalEstimatedProfitMinor,
            totalNetMinor: $this->totalNetMinor,
            vatRateCode: $this->vatRateCode,
            totalVatMinor: $this->totalVatMinor,
            totalGrossMinor: $this->totalGrossMinor,
            internalMarginMinor: $this->internalMarginMinor,
            currency: $this->currency,
            createdBy: $this->createdBy,
            approvedBy: $approvedBy,
            approvedAt: $approvedAt,
            createdAt: $this->createdAt,
            updatedAt: $approvedAt,
        );
    }
}
