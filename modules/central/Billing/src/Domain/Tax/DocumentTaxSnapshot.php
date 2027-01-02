<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Tax;

final readonly class DocumentTaxSnapshot
{
    /** @param list<DocumentTaxLineSnapshot> $lines */
    public function __construct(
        public string $snapshotRef,
        public string $snapshotVersion,
        public string $effectiveDate,
        public TaxConvention $convention,
        public string $currency,
        public int $currencyExponent,
        public int $netMinor,
        public int $taxMinor,
        public int $grossMinor,
        public array $lines,
        public string $inputDigest,
        public string $evidenceDigest,
        public string $resolver,
        public string $resolverVersion,
        public ?string $noTaxReason = null,
    ) {}
}
