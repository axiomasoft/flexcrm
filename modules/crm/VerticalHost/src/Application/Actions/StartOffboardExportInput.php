<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class StartOffboardExportInput
{
    public function __construct(
        #[FromRoute('slug')]
        public string $slug,
        public string $reasonCode = 'customer_offboard_request',
    ) {}
}
