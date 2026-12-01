<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Infrastructure\Eloquent;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Attendance\Application\TaskTimelogProjectionHandler;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;

final readonly class ProjectedTaskEvents implements TaskEventPublisher
{
    public function __construct(
        private TaskEventPublisher $events, private ScopedDatabasePort $database, private TaskTimelogProjectionHandler $projection,
    ) {}

    public function publish(string $event, string $taskId, int $version, array $payload): void
    {
        $this->events->publish($event, $taskId, $version, $payload);
        if ($event === 'tsk.timelog.added') {
            $company = $this->database->scope()->scopeId;
            $this->projection->handle($this->database->connection(), $company, ['company_id' => $company, 'task_id' => $taskId] + $payload);
        }
    }
}
