<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class UpgradeAppInput
{
    public function __construct(
        #[FromRoute('slug')]
        public string $slug,
        public ?string $targetVersion = null,
    ) {}
}
