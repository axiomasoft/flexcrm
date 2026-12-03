<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

final readonly class LinkEntityDependencyInput
{
    public function __construct(
        public string $predecessorType,
        public string $predecessorId,
        public string $successorType,
        public string $successorId,
        public string $depType = 'FS',
        public int $lagWorkMinutes = 0,
        public ?string $predecessorStartIso = null,
        public ?string $predecessorFinishIso = null,
    ) {}
}
