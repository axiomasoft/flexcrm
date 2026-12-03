<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Queries;

final readonly class ExecuteSavedViewOutput
{
    /**
     * @param list<array<string, string|int|bool|null>> $rows
     * @param list<string> $maskedFields
     * @param list<string> $strippedHiddenFields
     */
    public function __construct(
        public string $viewId,
        public string $entityType,
        public string $viewType,
        public array $rows,
        public array $maskedFields = [],
        public array $strippedHiddenFields = [],
        public ?string $nextCursor = null,
    ) {}
}
