<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Workspace;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Application\Actions\RecordTaskResultAction;
use FlexCrm\Modules\Tasks\Application\Dtos\RecordTaskResultInput;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use Illuminate\Database\Query\Builder;

final readonly class WorkList
{
    private const COLUMNS = [
        'id', 'project_id', 'title', 'description', 'priority', 'version', 'status', 'requires_acceptance',
        'author_id', 'assignee_id', 'due_at', 'created_at', 'updated_at',
    ];

    public function __construct(
        private ScopedDatabasePort $db,
        private TaskRepository $tasks,
        private RecordTaskResultAction $transitions,
        private TaskEventPublisher $events,
    ) {}

    private function query(AccessProof $actor, array $projectIds, bool $companyWide): Builder
    {
        $query = $this->db->connection()->table('tasks.tasks')->where('company_id', $actor->companyId());
        if (! $actor->allows('tasks.task.view')) {
            return $query->whereRaw('false');
        }

        return $query->whereNull('deleted_at')->where(function ($query) use ($projectIds, $actor, $companyWide) {
            $query->whereIn('project_id', $projectIds)->orWhere(function ($personal) use ($actor, $companyWide) {
                $personal->whereNull('project_id');
                if (! $companyWide) {
                    $personal->where(fn ($q) => $q->where('author_id', $actor->actorId())->orWhere('assignee_id', $actor->actorId()));
                }
            });
        });
    }

    public function countsByProject(AccessProof $actor, array $projectIds): array
    {
        return $this->query($actor, $projectIds, false)->whereNotNull('project_id')
            ->groupBy('project_id')->selectRaw('project_id, count(*) as amount')->pluck('amount', 'project_id')->all();
    }

    /** Search only names in the caller's visible directories. */
    public function page(AccessProof $actor, array $projects, array $users, bool $companyWide, array $filters, int $size): array
    {
        $query = $this->query($actor, array_keys($projects), $companyWide);
        if (isset($filters['project'])) {
            $query->where('project_id', $filters['project']);
        }
        $role = $filters['role'] ?? 'all';
        if ($role !== 'all') {
            $query->where($role === 'self' ? 'assignee_id' : 'author_id', $actor->actorId());
        }
        $text = trim($filters['q'] ?? '');
        if ($text !== '') {
            $pattern = '%'.addcslashes($text, '\\%_').'%';
            $assignees = array_keys(array_filter($users, static fn ($u) => mb_stripos($u->name, $text) !== false));
            $matchingProjects = array_keys(array_filter($projects, static fn ($p) => mb_stripos($p->title, $text) !== false));
            $query->where(fn ($q) => $q->where('title', 'ilike', $pattern)->orWhere('description', 'ilike', $pattern)
                ->orWhereIn('assignee_id', $assignees)->orWhereIn('project_id', $matchingProjects));
        }

        $closed = "status in ('done', 'cancelled')";
        $late = "not ($closed) and due_at < current_timestamp";
        $stats = (clone $query)->selectRaw("count(*) as total, count(*) filter (where $closed) as done,
            count(*) filter (where $late) as late")->first();
        $counts = ['all' => (int) $stats->total, 'open' => $stats->total - $stats->done,
            'done' => (int) $stats->done, 'late' => (int) $stats->late];
        $status = $filters['status'] ?? 'open';
        match ($status) {
            'done' => $query->whereRaw($closed),
            'open' => $query->whereRaw("not ($closed)"),
            'late' => $query->whereRaw($late),
            'all' => null,
        };
        if (($filters['sort'] ?? '') === 'due') {
            $query->orderBy('due_at');
        }
        $columns = array_values(array_diff(self::COLUMNS, ['description']));
        $items = $query->orderByDesc('created_at')->orderByDesc('id')
            ->forPage((int) ($filters['page'] ?? 1), $size)->get($columns)->all();

        return ['tasks' => $items, 'counts' => $counts, 'total' => $counts[$status]];
    }

    public function visible(AccessProof $actor, array $projectIds, bool $companyWide, ?string $taskId = null): array
    {
        $query = $this->query($actor, $projectIds, $companyWide);
        if ($taskId !== null) {
            $query->where('id', $taskId);
        }

        return $query->orderByDesc('created_at')->get(self::COLUMNS)->keyBy('id')->all();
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

    public function assertTransition(AccessProof $actor, TaskTransition $action, bool $maySubmit): void
    {
        $permission = match ($action) {
            TaskTransition::Complete => 'tasks.task.complete',
            TaskTransition::Accept, TaskTransition::Reject => 'tasks.task.accept',
            TaskTransition::Submit => 'tasks.task.submit',
            default => 'tasks.task.edit',
        };
        abort_unless($action === TaskTransition::Submit ? $maySubmit : $actor->allows($permission), 403);
    }

    public function transition(AccessProof $actor, string $id, int $version, TaskTransition $action, ?string $reason, OperationContext $context): void
    {
        $result = $this->transitions->execute(new RecordTaskResultInput($id, $version,
            rejectReason: $action === TaskTransition::Reject ? $reason : null,
            legacyReason: $action === TaskTransition::Reject ? null : $reason), $action, $context,
            static function (TaskSnapshot $task) use ($actor): void {
                abort_unless($task->authorId === $actor->actorId() || $task->assigneeId === $actor->actorId()
                    || $actor->allows('tasks.task.transition'), 403);
            });
        // The compatibility workspace response remains {ok:true}.
        if (($result->items['id'] ?? null) !== strtolower($id)) {
            throw new \LogicException('Invalid task transition receipt.');
        }
    }
}
