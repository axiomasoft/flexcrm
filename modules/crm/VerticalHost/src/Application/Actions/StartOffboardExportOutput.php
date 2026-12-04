<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;

final readonly class StartOffboardExportOutput
{
    /**
     * @param list<string> $purgeBlockerCodes
     */
    public function __construct(
        public string $installedAppId,
        public string $slug,
        public AppLifecycleState $lifecycleState,
        public array $purgeBlockerCodes,
        public ?string $purgeEligibleAfterIso = null,
    ) {}
}
