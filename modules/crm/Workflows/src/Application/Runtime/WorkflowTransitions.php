<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Runtime;

use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord;
use Illuminate\Database\ConnectionInterface;
use stdClass;

interface WorkflowTransitions
{
    public function fire(ConnectionInterface $db, WorkflowRecord $record, stdClass $row, string $status, array $changes = []): void;
}
