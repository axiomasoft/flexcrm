<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Queries;

final readonly class ListBoardsOutput
{
    /**
     * @param list<array<string, string|int|null>> $items
     */
    public function __construct(
        public array $items,
    ) {}
}
