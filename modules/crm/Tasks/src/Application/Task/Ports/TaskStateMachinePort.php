<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Ports;

use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;

interface TaskStateMachinePort
{
    public function fire(TaskSnapshot $task, TaskTransition $action, ?string $reason): int;
}
