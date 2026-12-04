<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Queries;

final readonly class ResolveExternalEntityLinksInput
{
    /**
     * @param list<string> $externalEntityRefs
     */
    public function __construct(
        public ?string $localEntityRef = null,
        public array $externalEntityRefs = [],
    ) {}
}
