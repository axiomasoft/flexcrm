<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\TimeLog\Services;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Tasks\Application\Kpi\Services\TaskPerformanceProjector;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\TimeLog\Ports\TimerRepository;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Modules\Tasks\Domain\TimeLog\ActiveTimer;

final readonly class TimerService
{
    public function __construct(
        private TimerRepository $timers,
        private TaskRepository $tasks,
        private TaskAccess $access,
        private TaskPerformanceProjector $performance,
        private TaskEventPublisher $events,
    ) {}

    public function start(TaskSnapshot $snapshot, string $actor, bool $autoStopPrevious): ActiveTimer
    {
        $company = $snapshot->companyId;
        $this->timers->lockUser($company, $actor);
        $previous = $this->timers->active($company, $actor);
        if ($previous !== null && !$autoStopPrevious) {
            throw TaskRuleViolation::conflict('timer_already_running', 'The actor already has an active timer.');
        }

        // Lock both tasks in a stable order when switching a running timer.
        $oldTask = null;
        if ($previous !== null && strcmp($previous->taskId, $snapshot->id) < 0) {
            $oldTask = $this->tasks->find($company, $previous->taskId, lock: true);
        }
        $task = $this->access->lockSnapshot($snapshot);
        if ($task->isClosed()) {
            throw TaskRuleViolation::conflict('tsk_invalid_transition', 'Timers cannot be started for closed tasks.');
        }
        $now = new DateTimeImmutable();
        if ($previous !== null) {
            $oldTask ??= $previous->taskId === $task->id ? $task : $this->tasks->find($company, $previous->taskId, lock: true);
            $log = $this->recordStop($oldTask, $previous, $now);
            $now = max($now, new DateTimeImmutable($log['stopped_at']));
        }

        return $this->timers->start($company, $task->id, $actor, $now);
    }

    /** @return array{id: string, duration_seconds: int, stopped_at: string} */
    public function stop(TaskSnapshot $snapshot, string $actor): array
    {
        $this->timers->lockUser($snapshot->companyId, $actor);
        $timer = $this->timers->active($snapshot->companyId, $actor);
        if ($timer === null || $timer->taskId !== $snapshot->id) {
            throw TaskRuleViolation::conflict('tsk_timer_not_running', 'The actor has no active timer on this task.');
        }
        $task = $this->access->lockSnapshot($snapshot);

        return $this->recordStop($task, $timer, new DateTimeImmutable());
    }

    /** @return array{id: string, duration_seconds: int, stopped_at: string} */
    private function recordStop(TaskSnapshot $task, ActiveTimer $timer, DateTimeImmutable $now): array
    {
        $seconds = $timer->elapsedSeconds($now);
        $stopped = $timer->startedAt->setTimezone(new DateTimeZone('UTC'))->modify('+'.$seconds.' seconds');
        $id = $this->timers->stopAndLog($task->companyId, $timer, $stopped, $seconds);
        $this->performance->logged($task->companyId, $timer->userId, $stopped, $seconds);
        $log = ['id' => $id, 'duration_seconds' => $seconds, 'stopped_at' => $stopped->format('Y-m-d\TH:i:s.uP')];
        $this->events->publish('tsk.timelog.added', $task->id, $task->version, $log + [
            'time_log_id' => $id, 'user_id' => $timer->userId, 'source' => 'timer',
            'started_at' => $timer->startedAt->format('Y-m-d\TH:i:s.uP'),
        ]);

        return $log;
    }
}
