<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;

final readonly class DisableAppOutput
{
    public function __construct(
        public string $installedAppId,
        public string $slug,
        public AppLifecycleState $previousState,
        public AppLifecycleState $lifecycleState,
        public int $deletedRowsCount,
    ) {}
}
