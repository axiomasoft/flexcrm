<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Queries;

use FlexCrm\Sdk\Attributes\FromQuery;

final readonly class ResolvePlacementsInput
{
    public function __construct(
        #[FromQuery('slot')]
        public string $slot,
        #[FromQuery('entity_ref')]
        public ?string $entity_ref = null,
    ) {}
}
