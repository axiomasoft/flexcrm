<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\TimeLog\Actions;

use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\TimeLog\Services\TimerService;

final readonly class StopTimerAction
{
    public function __construct(private TaskAccess $tasks, private AccessPipelinePort $access, private TimerService $timers) {}

    /** @return array{id: string, duration_seconds: int, stopped_at: string} */
    public function execute(string $taskId): array
    {
        $task = $this->tasks->snapshot($taskId);
        $grant = $this->tasks->authorize($task, 'tsk.task.edit');

        return $this->access->execute($grant, fn (): array => $this->timers->stop($task, $grant->actorId));
    }
}
