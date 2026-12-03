<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Actions;

use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewType;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewVisibility;

final readonly class CreateSavedViewInput
{
    /**
     * @param list<string> $displayFields
     */
    public function __construct(
        public string $entityType,
        public string $title,
        public ViewType $viewType = ViewType::List,
        public ViewVisibility $visibility = ViewVisibility::Private,
        public string $creatorTimezone = 'UTC',
        public string $filterAstJson = '{}',
        public string $sortSpecJson = '[]',
        public array $displayFields = [],
    ) {}
}
