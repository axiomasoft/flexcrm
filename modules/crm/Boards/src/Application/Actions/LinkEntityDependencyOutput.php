<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

final readonly class LinkEntityDependencyOutput
{
    public function __construct(
        public string $dependencyId,
        public string $predecessorType,
        public string $predecessorId,
        public string $successorType,
        public string $successorId,
        public string $depType,
        public int $lagWorkMinutes,
        public ?string $constrainedBoundary = null,
        public ?string $earliestSuccessorIso = null,
    ) {}
}
