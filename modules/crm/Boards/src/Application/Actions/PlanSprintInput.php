<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

use Flex\Sdk\Attributes\FromRoute;

final readonly class PlanSprintInput
{
    /**
     * @param list<string> $entityIds
     */
    public function __construct(
        #[FromRoute('boardId')]
        public string $boardId,
        public string $sprintId,
        public string $targetColumnId,
        public string $entityType,
        public array $entityIds,
    ) {}
}
