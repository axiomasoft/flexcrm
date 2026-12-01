<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Ports;

interface TaskEventPublisher
{
    /** @param array<string, mixed> $payload */
    public function publish(string $event, string $taskId, int $version, array $payload): void;
}
