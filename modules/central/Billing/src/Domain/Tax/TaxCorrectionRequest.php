<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Tax;

use DateTimeImmutable;

final readonly class TaxCorrectionRequest
{
    public function __construct(
        public string $sellerRef,
        public string $environment,
        public string $parentOccurrenceRef,
        public string $originalTaxSnapshotRef,
        public DateTimeImmutable $originalTaxPoint,
        public string $originalTaxSnapshotDigest,
        public string $jurisdiction,
        public DateTimeImmutable $correctionEffectiveDate,
        public string $inputDigest,
    ) {}
}
