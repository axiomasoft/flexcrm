<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

final readonly class DealTotalsDto
{
    /** @param list<array<string, int|string|null>> $lines */
    public function __construct(
        public string $currency,
        public int $subtotalMinor,
        public int $docDiscountMinor,
        public int $discountTotalMinor,
        public int $taxTotalMinor,
        public int $amountMinor,
        public array $lines,
    ) {}
}
