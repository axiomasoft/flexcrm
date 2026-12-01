<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Runtime;

use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowActor;
use Illuminate\Database\ConnectionInterface;

interface WorkflowEvents
{
    public function emit(ConnectionInterface $db, WorkflowActor $actor, string $event, string $key, int $revision, array $payload): void;
}
