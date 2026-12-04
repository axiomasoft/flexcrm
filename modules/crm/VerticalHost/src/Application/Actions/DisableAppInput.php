<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class DisableAppInput
{
    public function __construct(
        #[FromRoute('slug')]
        public string $slug,
        public string $reasonCode = 'manual_disable',
    ) {}
}
