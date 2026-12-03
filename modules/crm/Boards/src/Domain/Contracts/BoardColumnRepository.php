<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Contracts;

use FlexCrm\Modules\Boards\Domain\Entities\BoardColumn;

interface BoardColumnRepository
{
    /**
     * @return list<BoardColumn>
     */
    #[\NoDiscard]
    public function listByBoard(string $boardId): array;

    #[\NoDiscard]
    public function findById(string $boardId, string $columnId): ?BoardColumn;

    /**
     * Atomically replaces/upserts the ordered column set for a board.
     *
     * @param list<BoardColumn> $columns
     * @return list<BoardColumn>
     */
    public function saveBoardColumns(string $boardId, array $columns): array;
}
