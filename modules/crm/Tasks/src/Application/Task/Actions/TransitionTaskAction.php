<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Application\Kpi\Services\TaskPerformanceProjector;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskStateMachinePort;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRules;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;

final readonly class TransitionTaskAction
{
    public function __construct(
        private TaskAccess $access,
        private TaskStateMachinePort $machine,
        private TaskPerformanceProjector $performance,
        private TaskEventPublisher $events,
    ) {}

    /** @return array{id: string, status: string, version: int} */
    public function execute(string $id, TaskTransition $action, ?string $reason = null, ?int $version = null): array
    {
        $actor = $this->access->actor();
        $snapshot = $this->access->snapshot($id);
        TaskRules::assertAssignee($snapshot, $actor, $action);
        $grant = $action->reviewDecision()
            ? $this->access->authorizeReview($snapshot, $actor)
            : $this->access->authorize($snapshot, 'tsk.task.edit');
        $canAccept = $grant->permission === 'tsk.task.accept';

        return $this->access->withLockedTask($snapshot, $grant, function (TaskSnapshot $task) use ($actor, $action, $canAccept, $reason, $version): array {
            if ($version !== null && $task->version !== $version) {
                throw TaskRuleViolation::conflict('stale_version', 'The task changed. Refresh and retry.');
            }
            TaskRules::assertTransition($task, $actor, $action, $canAccept, $reason);
            $at = new DateTimeImmutable();
            $nextVersion = $this->machine->fire($task, $action, $at, $reason === null ? null : trim($reason));
            $this->performance->transitioned($task, $action, $at);
            foreach ($action->events() as $event) {
                $this->events->publish($event, $task->id, $nextVersion, [
                    'assignee_id' => $task->assigneeId,
                    'from_status' => $task->status,
                    'status' => $action->target(),
                    'action' => $action->value,
                ]);
            }

            return ['id' => $task->id, 'status' => $action->target(), 'version' => $nextVersion];
        });
    }
}
