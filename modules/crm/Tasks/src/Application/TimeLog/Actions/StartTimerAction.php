<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\TimeLog\Actions;

use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\TimeLog\Services\TimerService;
use FlexCrm\Modules\Tasks\Domain\TimeLog\ActiveTimer;

final readonly class StartTimerAction
{
    public function __construct(private TaskAccess $tasks, private AccessPipelinePort $access, private TimerService $timers) {}

    public function execute(string $taskId, bool $autoStopPrevious = false): ActiveTimer
    {
        $task = $this->tasks->snapshot($taskId);
        $grant = $this->tasks->authorize($task, 'tsk.task.edit');

        return $this->access->execute($grant, fn (): ActiveTimer => $this->timers->start($task, $grant->actorId, $autoStopPrevious));
    }
}
