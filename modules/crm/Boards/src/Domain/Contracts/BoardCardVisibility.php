<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Contracts;

use FlexCrm\Modules\Boards\Domain\Entities\Board;
use FlexCrm\Sdk\Operations\OperationContext;

interface BoardCardVisibility
{
    /**
     * Filters candidate entity IDs to those visible to the current actor within the board's scope.
     * Must run before page limits, aggregates, and ID disclosure.
     *
     * @param list<string> $entityIds
     * @return list<string>
     */
    #[\NoDiscard]
    public function filterVisibleEntityIds(Board $board, string $entityType, array $entityIds, OperationContext $ctx): array;

    #[\NoDiscard]
    public function isEntityVisible(Board $board, string $entityType, string $entityId, OperationContext $ctx): bool;
}
