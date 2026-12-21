<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Queries;

use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class GetBoardCardsInput
{
    public function __construct(
        #[FromRoute('boardId')]
        public string $boardId,
        #[FromQuery('columnId')]
        public ?string $columnId = null,
        #[FromQuery('sprintId')]
        public ?string $sprintId = null,
        /** @var list<string> */
        public array $candidateEntityIds = [],
        #[FromQuery('limit')]
        public int $limit = 50,
        #[FromQuery('cursor')]
        public ?string $cursor = null,
    ) {}
}
