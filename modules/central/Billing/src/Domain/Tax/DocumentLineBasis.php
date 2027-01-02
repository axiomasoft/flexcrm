<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Tax;

final readonly class DocumentLineBasis
{
    public function __construct(
        public string $lineRef,
        public string $taxCode,
        public int $netMinor,
        public int $discountMinor = 0,
    ) {}
}
