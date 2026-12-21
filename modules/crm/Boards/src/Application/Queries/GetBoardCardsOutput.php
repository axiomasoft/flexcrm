<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Queries;

final readonly class GetBoardCardsOutput
{
    /**
     * @param list<array<string, string|int|bool|null>> $columns
     * @param list<array<string, string|null>> $cards
     */
    public function __construct(
        public string $boardId,
        public string $columnMode,
        public array $columns,
        public array $cards,
        public ?string $nextCursor = null,
        public ?string $positionVersion = null,
        public int $policyEpoch = 1,
    ) {}
}
