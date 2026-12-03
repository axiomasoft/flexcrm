<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

final readonly class PlanSprintOutput
{
    public function __construct(
        public string $boardId,
        public string $sprintId,
        public string $columnId,
        public int $plannedCardsCount,
    ) {}
}
