<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Ports;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

interface TaskDeadlineRepository
{
    public function lockTask(object $db, string $company, string $id): ?TaskSnapshot;

    public function markOverdue(object $db, TaskSnapshot $task, DateTimeImmutable $at): void;
}
