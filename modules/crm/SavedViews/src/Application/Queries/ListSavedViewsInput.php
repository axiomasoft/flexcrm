<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Queries;

final readonly class ListSavedViewsInput
{
    public function __construct(
        public ?string $entityType = null,
        public ?string $cursor = null,
        public int $limit = 50,
    ) {}
}
