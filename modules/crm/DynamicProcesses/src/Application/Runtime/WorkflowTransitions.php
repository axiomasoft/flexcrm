<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Runtime;

use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord;
use Illuminate\Database\ConnectionInterface;
use stdClass;

interface WorkflowTransitions
{
    public function fire(ConnectionInterface $db, WorkflowRecord $record, stdClass $row, string $status, array $changes = []): void;
}
