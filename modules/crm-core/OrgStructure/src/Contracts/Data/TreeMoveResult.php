<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Contracts\Data;

final readonly class TreeMoveResult
{
    public function __construct(
        public string $nodeId,
        public string $oldPath,
        public string $newPath,
        public int $rewrittenCount,
        public int $orgEpoch,
    ) {}
}
