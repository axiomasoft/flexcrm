<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Actions;

use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewType;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewVisibility;

final readonly class UpdateSavedViewInput
{
    /**
     * @param list<string>|null $displayFields
     */
    public function __construct(
        public string $viewId,
        public int $expectedVersion,
        public ?string $title = null,
        public ?ViewType $viewType = null,
        public ?ViewVisibility $visibility = null,
        public ?string $creatorTimezone = null,
        public ?string $filterAstJson = null,
        public ?string $sortSpecJson = null,
        public ?array $displayFields = null,
    ) {}
}
