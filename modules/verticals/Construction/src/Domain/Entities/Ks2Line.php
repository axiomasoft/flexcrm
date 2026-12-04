<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Entities;

final readonly class Ks2Line
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $ks2ActId,
        public string $estimateItemId,
        public int $lineNo,
        public string $normativeCode,
        public string $workName,
        public string $okeiUnitCode,
        public string $quantityFixed6,
        public int $unitPriceNetMinor,
        public int $lineNetMinor,
        public int $lineVatMinor,
        public int $lineGrossMinor,
    ) {}
}
