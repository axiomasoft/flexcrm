<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Actions;

final readonly class ShareSavedViewInput
{
    public function __construct(
        public string $viewId,
        public int $expectedVersion,
        public string $sharesJson = '[]',
    ) {}
}
