<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

final readonly class IssueSiblingLaunchTokenInput
{
    public function __construct(
        public string $appSlug,
        public string $placementCode,
        public ?string $entityRef = null,
        public ?string $audienceOverride = null,
    ) {}
}
