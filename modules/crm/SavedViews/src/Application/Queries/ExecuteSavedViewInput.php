<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Queries;

final readonly class ExecuteSavedViewInput
{
    /**
     * @param list<string>|null $adHocDisplayFields
     * @param list<string> $sortValues
     */
    public function __construct(
        public string $viewId,
        public int $limit = 50,
        public ?string $cursorId = null,
        public array $sortValues = [],
        public ?string $adHocFilterAstJson = null,
        public ?string $adHocSortSpecJson = null,
        public ?array $adHocDisplayFields = null,
        public ?string $creatorTimezone = null,
    ) {}
}
