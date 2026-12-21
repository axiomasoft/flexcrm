<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class MoveBoardCardInput
{
    public function __construct(
        #[FromRoute('boardId')]
        public string $boardId,
        public string $entityType,
        public string $entityId,
        public string $targetColumnId,
        public ?string $prevRankKey = null,
        public ?string $nextRankKey = null,
        public ?string $fromStageId = null,
        public ?string $sprintId = null,
        public int $causationDepth = 0,
        public ?string $expectedVersion = null,
    ) {}
}
