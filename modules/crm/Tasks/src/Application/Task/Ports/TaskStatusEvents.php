<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Ports;

use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Sdk\Operations\OperationContext;

interface TaskStatusEvents
{
    public function statusChanged(TaskSnapshot $task, string $status, int $version, ?string $reason, OperationContext $context): void;
}
