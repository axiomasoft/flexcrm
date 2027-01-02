<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Tax;

use DateTimeImmutable;

final readonly class TaxCorrectionPolicySnapshot
{
    public function __construct(
        public string $policyRef,
        public string $policyVersion,
        public string $treatment,
        public TaxSnapshot $selected,
        public DateTimeImmutable $effectiveFrom,
        public ?DateTimeImmutable $effectiveTo,
        public string $inputDigest,
        public string $digest,
        public string $resolverVersion,
    ) {}
}
