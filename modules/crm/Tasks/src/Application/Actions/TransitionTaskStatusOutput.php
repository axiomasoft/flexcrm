<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

final readonly class TransitionTaskStatusOutput
{
    public function __construct(
        public string $taskId,
        public string $previousStatus,
        public string $currentStatus,
        public int $newVersion,
        public string $transitionedAtIso8601,
    ) {}
}
