<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Entities;

final readonly class EstimateItem
{
    public const array ITEM_KINDS = ['work', 'material', 'machinery', 'equipment', 'transport'];

    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $estimateId,
        public string $sectionCode,
        public int $lineNo,
        public string $normativeCode,
        public string $itemKind,
        public string $name,
        public string $okeiUnitCode,
        public string $unitLabel,
        public string $quantityFixed6,
        public int $unitPriceNetMinor,
        public int $overheadBps,
        public int $profitBps,
        public int $lineNetMinor,
        public int $internalUnitCostMinor,
        public string $closedQuantityCumulFixed6,
    ) {}

    #[\NoDiscard]
    public function withClosedQuantityCumul(string $closedQuantityCumulFixed6): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            estimateId: $this->estimateId,
            sectionCode: $this->sectionCode,
            lineNo: $this->lineNo,
            normativeCode: $this->normativeCode,
            itemKind: $this->itemKind,
            name: $this->name,
            okeiUnitCode: $this->okeiUnitCode,
            unitLabel: $this->unitLabel,
            quantityFixed6: $this->quantityFixed6,
            unitPriceNetMinor: $this->unitPriceNetMinor,
            overheadBps: $this->overheadBps,
            profitBps: $this->profitBps,
            lineNetMinor: $this->lineNetMinor,
            internalUnitCostMinor: $this->internalUnitCostMinor,
            closedQuantityCumulFixed6: $closedQuantityCumulFixed6,
        );
    }
}
