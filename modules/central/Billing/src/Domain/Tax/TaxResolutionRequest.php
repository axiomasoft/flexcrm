<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Tax;

use DateTimeImmutable;

final readonly class TaxResolutionRequest
{
    public function __construct(
        public string $sellerRef,
        public string $environment,
        public string $componentRef,
        public string $jurisdictionHint,
        public string $currency,
        public DateTimeImmutable $taxPoint,
        public string $inputDigest,
    ) {}
}
