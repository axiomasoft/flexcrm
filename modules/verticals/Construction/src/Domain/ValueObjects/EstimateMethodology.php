<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\ValueObjects;

/**
 * Pricing methodology for construction estimates under Minstroy Order 421/pr.
 */
enum EstimateMethodology: string
{
    case Rim421Pr = 'rim_421pr';
    case Bim421Pr = 'bim_421pr';
    case Commercial = 'commercial';

    #[\NoDiscard]
    public function requires421PrAudit(): bool
    {
        return $this === self::Rim421Pr || $this === self::Bim421Pr;
    }
}
