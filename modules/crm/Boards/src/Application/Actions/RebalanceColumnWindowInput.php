<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class RebalanceColumnWindowInput
{
    public function __construct(
        #[FromRoute('boardId')]
        public string $boardId,
        public string $columnId,
        public int $windowSize = 512,
        public ?string $aroundRankKey = null,
    ) {}
}
