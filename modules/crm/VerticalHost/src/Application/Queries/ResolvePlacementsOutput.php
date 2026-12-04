<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Queries;

use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\ResolvedPlacement;

final readonly class ResolvePlacementsOutput
{
    /**
     * @param list<ResolvedPlacement> $placements
     */
    public function __construct(
        public array $placements,
        public int $totalCount,
    ) {}
}
