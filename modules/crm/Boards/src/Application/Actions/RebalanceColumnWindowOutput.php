<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

final readonly class RebalanceColumnWindowOutput
{
    public function __construct(
        public string $boardId,
        public string $columnId,
        public int $rebalancedCount,
        public int $maxKeyLengthAfter,
    ) {}
}
