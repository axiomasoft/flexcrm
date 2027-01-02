<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Tax;

final readonly class TaxSnapshotRequest
{
    /**
     * @param array<string, mixed> $buyerSnapshot
     * @param list<DocumentLineBasis> $lines
     */
    public function __construct(
        public string $sellerRef,
        public string $environment,
        public string $jurisdictionRef,
        public string $currency,
        public int $currencyExponent,
        public string $roundingMode,
        public TaxConvention $convention,
        public DiscountTaxOrder $discountTaxOrder,
        public array $buyerSnapshot,
        public array $lines,
        public string $inputDigest,
    ) {}
}
