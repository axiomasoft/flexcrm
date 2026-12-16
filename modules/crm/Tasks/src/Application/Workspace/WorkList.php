<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Workspace;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskStateMachine;
use FlexCrm\Modules\Tasks\Domain\Contracts\ChecklistRepository;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRules;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;

final readonly class WorkList
{
    public function __construct(
        private ScopedDatabasePort $db,
        private TaskRepository $tasks,
        private TaskStateMachine $machine,
        private TaskEventPublisher $events,
        private ChecklistRepository $checklists,
    ) {}

    public function visible(AccessProof $actor, array $projectIds, bool $companyWide, ?string $taskId = null): array
    {
        if (! $actor->allows('tasks.task.view')) {
            return [];
        }
        $query = $this->db->connection()->table('tasks.tasks')->where('company_id', $actor->companyId())
            ->whereNull('deleted_at')->where(function ($query) use ($projectIds, $actor, $companyWide) {
                $query->whereIn('project_id', $projectIds)->orWhere(function ($personal) use ($actor, $companyWide) {
                    $personal->whereNull('project_id');
                    if (! $companyWide) {
                        $personal->where(fn ($q) => $q->where('author_id', $actor->actorId())->orWhere('assignee_id', $actor->actorId()));
                    }
                });
            });

        if ($taskId !== null) {
            $query->where('id', $taskId);
        }

        return $query->orderByDesc('created_at')->get([
            'id', 'project_id', 'title', 'description', 'priority', 'version', 'status', 'requires_acceptance',
            'author_id', 'assignee_id', 'due_at', 'created_at', 'updated_at',
        ])->keyBy('id')->all();
    }

    public function registerProject(AccessProof $actor, string $id, string $name): void
    {
        $this->db->connection()->table('tasks.projects')->insert([
            'company_id' => $actor->companyId(), 'id' => $id, 'owner_id' => $actor->actorId(),
            'code' => 'P'.strtoupper(substr(str_replace('-', '', $id), -12)), 'name' => $name,
        ]);
    }

    public function create(AccessProof $actor, array $fields): string
    {
        abort_unless($actor->allows('tasks.task.create'), 403);
        $priority = $fields['priority'];
        unset($fields['priority']);
        $task = $this->tasks->create($actor->companyId(), $actor->actorId(), $fields, new DateTimeImmutable);
        $this->db->connection()->table('tasks.tasks')->where('company_id', $actor->companyId())
            ->where('id', $task->id)->update(['priority' => $priority]);
        $this->events->publish('tsk.task.created', $task->id, $task->version, ['assignee_id' => $task->assigneeId]);

        return $task->id;
    }

    public function transition(AccessProof $actor, string $id, int $version, TaskTransition $action, ?string $reason, bool $maySubmit): void
    {
        $permission = match ($action) {
            TaskTransition::Complete => 'tasks.task.complete',
            TaskTransition::Accept, TaskTransition::Reject => 'tasks.task.accept',
            TaskTransition::Submit => 'tasks.task.submit',
            default => 'tasks.task.edit',
        };
        abort_unless($action === TaskTransition::Submit ? $maySubmit : $actor->allows($permission), 403);
        $task = $this->tasks->find($actor->companyId(), $id, true);
        abort_unless($task->version === $version, 409);
        abort_unless($task->authorId === $actor->actorId() || $task->assigneeId === $actor->actorId()
            || $actor->allows('tasks.task.transition'), 403);
        TaskRules::assertTransition($task, $actor->actorId(), $action, $actor->allows('tasks.task.accept'), $reason);
        if ($action->target() === 'done') {
            $this->checklists->findByTask($task->companyId, $task->id)->assertAllMandatoryCompleted();
        }
        $next = $this->machine->fire($task, $action, $reason);
        foreach ($action->events() as $event) {
            $this->events->publish($event, $id, $next, [
                'assignee_id' => $task->assigneeId, 'from_status' => $task->status,
                'status' => $action->target(), 'action' => $action->value,
            ]);
        }
    }
}
