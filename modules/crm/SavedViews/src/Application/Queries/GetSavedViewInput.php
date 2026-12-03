<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Queries;

final readonly class GetSavedViewInput
{
    public function __construct(
        public string $viewId,
    ) {}
}
