<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\TimeLog\Ports;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Domain\TimeLog\ActiveTimer;

interface TimerRepository
{
    public function lockUser(string $company, string $user): void;

    public function active(string $company, string $user): ?ActiveTimer;

    public function start(string $company, string $task, string $user, DateTimeImmutable $at): ActiveTimer;

    public function stopAndLog(string $company, ActiveTimer $timer, DateTimeImmutable $at, int $seconds): string;
}
