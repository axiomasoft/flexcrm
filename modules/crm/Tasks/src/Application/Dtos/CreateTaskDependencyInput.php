<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class CreateTaskDependencyInput
{
    public function __construct(
        public string $id,
        public string $successorTaskId,
        public string $dependencyType,
        public int $lagMinutes = 0,
        public ?int $predecessorExpectedVersion = null,
        public ?int $successorExpectedVersion = null,
    ) {}
}
