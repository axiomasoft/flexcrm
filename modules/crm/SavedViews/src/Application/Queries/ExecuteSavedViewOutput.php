<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Queries;

final readonly class ExecuteSavedViewOutput
{
    /**
     * @param list<array<string, string|int|bool|null>> $rows
     * @param list<string> $_fls_masked_fields
     */
    public function __construct(
        public string $viewId,
        public string $entityType,
        public string $viewType,
        public array $rows,
        public array $_fls_masked_fields = [],
        public ?string $nextCursor = null,
    ) {}
}
