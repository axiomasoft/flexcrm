<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Tax;

final readonly class DocumentTaxLineSnapshot
{
    public function __construct(
        public string $lineRef,
        public string $taxCode,
        public string $rate,
        public int $netMinor,
        public int $taxMinor,
        public int $grossMinor,
    ) {}
}
