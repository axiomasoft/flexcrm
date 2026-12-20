<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use FlexCrm\Modules\Tasks\Application\Dtos\GetTaskInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\ReadTaskAction;
use FlexCrm\Modules\Tasks\Application\Task\Actions\TransitionTaskAction;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use FlexCrm\Modules\Tasks\Domain\Contracts\ChecklistRepository;
use FlexCrm\Modules\Tasks\Domain\Task\{TaskRules, TaskRuleViolation, TaskSnapshot, TaskTransition};
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\RecordTaskResultRepository;
use FlexCrm\Modules\Access\Contracts\{FieldPolicyEnforcer, FieldPolicyMode};
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\WireError;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.task.get', mutation: false, summary: 'Get task details by ID')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/tasks/{id}')]
#[ExposeMcp(name: 'tasks_get_task', description: 'Retrieve task details by task UUID.', readOnlyHint: true)]
#[RequiresPermission('tsk.task.view')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class GetTaskQuery
{
    public function __construct(
        private ReadTaskAction $action,
        private TaskAccess $tasks,
        private TransitionTaskAction $transitions,
        private RecordTaskResultRepository $results,
        private ChecklistRepository $checklists,
        private ScopedDatabasePort $db,
        private FieldPolicyEnforcer $projection,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] GetTaskInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $id = strtolower($in->id);
        $row = $this->action->execute($id);
        $snapshot = $this->tasks->snapshot($id);
        $grant = $this->tasks->authorize($snapshot, 'tsk.task.view', input: null, fields: [
            'actions', 'resultFormats', 'attemptsSummary', 'attemptsSummary.count', 'activeTimer', 'activeTimer.task_id', 'activeTimer.started_at',
            'checklistCount', 'coassigneeCount', 'watcherCount', 'dependencyCount',
        ]);
        if (($row['id'] ?? null) !== $id || ($row['version'] ?? null) !== $snapshot->version) {
            return new TasksPayloadOutput($row);
        }
        $metadata = $this->tasks->withLockedTask($snapshot, $grant, function (TaskSnapshot $task) use ($grant): array {
            $data = [];
            if ($grant->fields->mode('attemptsSummary')->covers(FieldPolicyMode::ReadOnly)) {
                $data['attemptsSummary'] = $this->results->summary($task);
            }
            if ($grant->fields->mode('checklistCount')->covers(FieldPolicyMode::ReadOnly)) {
                $data['checklistCount'] = count($this->checklists->findByTask($task->companyId, $task->id)->items);
            }
            if ($grant->fields->mode('coassigneeCount')->covers(FieldPolicyMode::ReadOnly)) {
                $data['coassigneeCount'] = count($task->coassigneeIds);
            }
            if ($grant->fields->mode('watcherCount')->covers(FieldPolicyMode::ReadOnly)) {
                $db = $this->db->connection();
                $data['watcherCount'] = $db->table(TaskTable::TaskWatchers->qualified($db))
                    ->where(['company_id' => $task->companyId, 'task_id' => $task->id])->count();
            }
            if ($grant->fields->mode('dependencyCount')->covers(FieldPolicyMode::ReadOnly)) {
                $db = $this->db->connection();
                $data['dependencyCount'] = $db->table(TaskTable::Dependencies->qualified($db))->where('company_id', $task->companyId)
                    ->where(fn ($query) => $query->where('predecessor_task_id', $task->id)->orWhere('successor_task_id', $task->id))->count();
            }
            return $data;
        });
        $actions = [];
        if ($grant->fields->mode('actions')->covers(FieldPolicyMode::ReadOnly)) {
            foreach (TaskTransition::cases() as $transition) {
                try {
                    $mutation = $this->transitions->authorize($snapshot, $grant->actorId, $transition);
                    $formats = [];
                    if ($transition === TaskTransition::Submit) {
                        if (!$grant->fields->mode('resultFormats')->covers(FieldPolicyMode::ReadOnly)) {
                            continue;
                        }
                        $mutation = $this->tasks->authorize($snapshot, $mutation->permission, fields: ['result', 'result.text', 'result.url', 'result.files', 'result.files.nodeId', 'result.files.revisionId']);
                        if (!$mutation->fields->mode('result')->covers(FieldPolicyMode::ReadWrite)) {
                            continue;
                        }
                        foreach (['text', 'url'] as $format) {
                            if ($mutation->fields->mode('result.'.$format)->covers(FieldPolicyMode::ReadWrite)) {
                                $formats[] = $format;
                            }
                        }
                        if ($mutation->fields->mode('result.files')->covers(FieldPolicyMode::ReadWrite)
                            && $mutation->fields->mode('result.files.nodeId')->covers(FieldPolicyMode::ReadWrite)
                            && $mutation->fields->mode('result.files.revisionId')->covers(FieldPolicyMode::ReadWrite)) {
                            $formats[] = 'files';
                        }
                        if ($formats === []) {
                            continue;
                        }
                    } elseif ($transition === TaskTransition::Reject) {
                        $mutation = $this->tasks->authorize($snapshot, $mutation->permission, fields: ['reason'],
                            asAuthor: in_array($mutation->permission, ['tasks.task.edit', 'tsk.task.edit'], true));
                        if (!$mutation->fields->mode('reason')->covers(FieldPolicyMode::ReadWrite)) {
                            continue;
                        }
                    }
                    $this->tasks->withLockedTask($snapshot, $mutation, function (TaskSnapshot $task) use ($mutation, $transition): void {
                        TaskRules::assertTransition($task, $mutation->actorId, $transition,
                            in_array($mutation->permission, ['tasks.task.accept', 'tsk.task.accept'], true), 'review');
                        if ($transition->target() === 'done') {
                            $this->checklists->findByTask($task->companyId, $task->id)->assertAllMandatoryCompleted();
                        }
                    });
                    $actions[] = $transition->value;
                    if ($transition === TaskTransition::Submit) {
                        $metadata['resultFormats'] = $formats;
                    }
                } catch (TaskRuleViolation|WireError|DomainProblem $error) {
                    if (self::status($error) >= 500) {
                        throw $error;
                    }
                }
            }
        }
        try {
            $edit = $this->tasks->authorize($snapshot, 'tsk.task.edit');
            $timer = $this->tasks->withLockedTask($snapshot, $edit, function (TaskSnapshot $task) use ($grant): ?object {
                // Timer writers lock the actor and timer before tasks. This detail query only observes their state.
                $db = $this->db->connection();
                return $db->table(TaskTable::Timers->qualified($db))->where(['company_id' => $task->companyId, 'user_id' => $grant->actorId])
                    ->whereNull('stopped_at')->first(['task_id', 'started_at']);
            });
            if ($timer === null && !$snapshot->isClosed()) {
                $actions[] = 'timer_start';
            } elseif ($timer?->task_id === $snapshot->id) {
                $actions[] = 'timer_stop';
            }
            $metadata['activeTimer'] = $timer?->task_id === $snapshot->id ? [
                'task_id' => $timer->task_id, 'started_at' => (new \DateTimeImmutable($timer->started_at))->format('Y-m-d\TH:i:s.uP'),
            ] : null;
        } catch (TaskRuleViolation|WireError|DomainProblem $error) {
            if (self::status($error) >= 500) {
                throw $error;
            }
        }
        $metadata['actions'] = $actions;
        $visible = $this->projection->projectRead($grant->fields, $metadata);
        if (!in_array('submit', $visible['actions'] ?? [], true)) {
            unset($visible['resultFormats']);
        }
        if (array_key_exists('activeTimer', $metadata) && $metadata['activeTimer'] === null
            && $grant->fields->mode('activeTimer')->covers(FieldPolicyMode::ReadOnly)) {
            $visible['activeTimer'] = null;
        }
        return new TasksPayloadOutput($row + $visible);
    }

    private static function status(TaskRuleViolation|WireError|DomainProblem $error): int
    {
        return $error instanceof DomainProblem ? $error->httpStatus() : $error->status;
    }
}
