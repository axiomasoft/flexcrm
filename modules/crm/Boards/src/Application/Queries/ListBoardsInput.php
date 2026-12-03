<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Queries;

use FlexCrm\Sdk\Attributes\FromQuery;

final readonly class ListBoardsInput
{
    public function __construct(
        #[FromQuery('projectId')]
        public ?string $projectId = null,
        #[FromQuery('entityType')]
        public ?string $entityType = null,
        #[FromQuery('columnMode')]
        public ?string $columnMode = null,
        #[FromQuery('limit')]
        public int $limit = 20,
    ) {}
}
