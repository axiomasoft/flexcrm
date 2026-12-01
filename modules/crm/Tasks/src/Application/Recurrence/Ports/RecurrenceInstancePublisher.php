<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Recurrence\Ports;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Tasks\Domain\Recurrence\RecurrenceRule;
use Illuminate\Database\ConnectionInterface;

interface RecurrenceInstancePublisher
{
    public function publish(
        ConnectionInterface $db,
        ScopeContext $scope,
        RecurrenceRule $rule,
        string $taskId,
        string $occurrenceKey,
        DateTimeImmutable $now,
    ): void;
}
