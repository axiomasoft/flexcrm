<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Wakeups;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;

interface WorkflowWakeups
{
    public function schedule(ConnectionInterface $db, string $company, WakeupTypeRegistry $type, string $key,
        string $entityType, string $entityId, DateTimeImmutable $dueAt, array $payload = []): void;

    public function cancelApproval(ConnectionInterface $db, string $company, string $assignmentId, int $epoch): void;
}
