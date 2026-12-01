<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Ports;

interface TaskParticipantRepository
{
    public function countCoassignees(string $company, string $taskId): int;

    public function addCoassignee(string $company, string $taskId, string $user, string $actor): void;

    public function removeCoassignee(string $company, string $taskId, string $user): bool;

    public function setWatcher(string $company, string $taskId, string $user, bool $watching): void;
}
