<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Queries;

use FlexCrm\Sdk\Attributes\FromQuery;

final readonly class ListInstalledAppsInput
{
    public function __construct(
        #[FromQuery('delivery_tier')]
        public ?string $deliveryTier = null,
    ) {}
}
