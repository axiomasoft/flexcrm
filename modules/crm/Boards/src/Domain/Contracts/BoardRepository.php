<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Contracts;

use FlexCrm\Modules\Boards\Domain\Entities\Board;

interface BoardRepository
{
    public function save(Board $board, ?int $expectedVersion = null): Board;

    #[\NoDiscard]
    public function findById(string $boardId): ?Board;

    /**
     * @return list<Board>
     */
    #[\NoDiscard]
    public function listVisible(?string $projectId = null, ?string $entityType = null, ?string $columnMode = null, int $limit = 50): array;
}
