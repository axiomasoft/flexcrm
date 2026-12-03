<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Entities;

/**
 * Per-user SavedView pin ordering entry backed by `views.saved_view_pins`.
 */
final readonly class SavedViewPin
{
    public function __construct(
        public string $userId,
        public string $savedViewId,
        public string $companyId,
        public int $sortOrder = 0,
    ) {}
}
