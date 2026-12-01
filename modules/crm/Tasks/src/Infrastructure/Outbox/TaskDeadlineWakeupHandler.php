<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Outbox;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Tasks\Application\Kpi\Ports\PerformanceRepository;
use FlexCrm\Modules\Tasks\Application\Kpi\Services\TaskPerformanceProjector;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskDeadlineRepository;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface;
use FlexCrm\Modules\Tasks\Domain\Kpi\PerformanceMetric;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

final readonly class TaskDeadlineWakeupHandler implements WakeupHandlerInterface
{
    public function __construct(
        private WakeupTypeRegistry $type,
        private TaskDeadlineRepository $tasks,
        private PerformanceRepository $performance,
        private OutboxTaskEventPublisher $events,
    ) {
        if (!in_array($type, [WakeupTypeRegistry::DueReminder, WakeupTypeRegistry::OverdueEscalation], true)) {
            throw new InvalidArgumentException('A task deadline wakeup type is required.');
        }
    }

    public function type(): WakeupTypeRegistry
    {
        return $this->type;
    }

    public function handle(ConnectionInterface $db, ScopeContext $scope, WakeupContext $lease): WakeupOutcome
    {
        $wakeup = $lease->wakeup;
        if ($wakeup->entityType !== 'tsk.task' || !is_string($dueAt = $wakeup->payload->task_due_at ?? null)) {
            return WakeupOutcome::Done;
        }
        $task = $this->tasks->lockTask($db, $lease->companyId, $wakeup->entityId);
        if ($task === null || $task->isClosed() || $task->dueAt === null || $task->dueAt != new DateTimeImmutable($dueAt)) {
            return WakeupOutcome::Done;
        }
        $now = new DateTimeImmutable();
        $payload = ['assignee_id' => $task->assigneeId, 'due_at' => $task->dueAt->format('Y-m-d\TH:i:s.uP')];
        if ($this->type === WakeupTypeRegistry::DueReminder && $task->dueAt > $now) {
            $this->events->write($db, $scope, 'tasks.wakeup.due', $task->id, $task->version, [
                'wakeup_id' => $lease->id, 'wakeup_type' => $this->type->value,
                'entity_type' => $wakeup->entityType, 'entity_id' => $task->id,
                'due_at' => $wakeup->dueAt->format('Y-m-d\TH:i:s.uP'), 'task_due_at' => $payload['due_at'],
                'dedupe_key' => $wakeup->dedupeKey, 'payload_json' => (array) $wakeup->payload,
                'assignee_id' => $task->assigneeId,
            ]);
        } elseif ($this->type === WakeupTypeRegistry::OverdueEscalation && $task->dueAt <= $now && $task->overdueAt === null) {
            $this->tasks->markOverdue($db, $task, $now);
            $this->performance->increment($db, $task->companyId, $task->assigneeId, TaskPerformanceProjector::utcDay($now), PerformanceMetric::Overdue, 1);
            $this->events->write($db, $scope, 'tsk.task.overdue', $task->id, $task->version, $payload);
        }

        return WakeupOutcome::Done;
    }
}
