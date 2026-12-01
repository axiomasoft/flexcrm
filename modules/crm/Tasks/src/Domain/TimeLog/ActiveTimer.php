<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\TimeLog;

use DateTimeImmutable;

final readonly class ActiveTimer
{
    public function __construct(
        public string $id,
        public string $taskId,
        public string $userId,
        public DateTimeImmutable $startedAt,
    ) {}

    public function elapsedSeconds(DateTimeImmutable $now): int
    {
        return max(1, min(86400, $now->getTimestamp() - $this->startedAt->getTimestamp()
            - (int) ($now->format('u') < $this->startedAt->format('u'))));
    }
}
