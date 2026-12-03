<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

final readonly class ListProjectsOutput
{
    /**
     * @param list<array<string, string|int|bool|null>> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextAfterId = null,
    ) {}
}
