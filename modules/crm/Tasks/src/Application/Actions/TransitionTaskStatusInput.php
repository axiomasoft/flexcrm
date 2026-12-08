<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Domain\Enums\TaskStatus;
use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class TransitionTaskStatusInput
{
    public function __construct(
        #[FromRoute('taskId')]
        public string $taskId,
        public TaskStatus $targetStatus,
        public int $expectedVersion,
        public ?string $reason = null,
    ) {}
}
