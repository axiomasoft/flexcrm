<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use Closure;
use DateTimeImmutable;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Access\Contracts\{AccessPipeline, PreparedAuthorization};
use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskFromSourceInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Kpi\Services\TaskPerformanceProjector;
use FlexCrm\Modules\Tasks\Application\Queries\ReadTaskSourceQuery;
use FlexCrm\Modules\Tasks\Application\Task\Ports\{TaskEventPublisher, TaskRepository};
use FlexCrm\Modules\Tasks\Application\Task\Services\{ScheduleTaskDeadlines, TaskAccess, TaskFieldPaths};
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\CreateTaskFromSourceRepository;
use FlexCrm\Sdk\Attributes\{ExposeRest, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\Connection;

#[Operation(id: 'tasks.task.create_from_source', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Create a task from a visible message')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/tasks/from-source', successStatus: 201)]
#[RequiresPermission('tsk.task.create')]
#[RequiresEntitlement(featureKey: TaskAccess::FEATURE)]
final readonly class CreateTaskFromSourceAction
{
    /** @param Closure(Connection,string,string,string,?string):void $assertAssignment */
    public function __construct(
        private AccessPipeline $access,
        private CreateTaskFromSourceRepository $origins,
        private ReadTaskSourceQuery $visibility,
        private TaskRepository $tasks,
        private TaskPerformanceProjector $performance,
        private TaskEventPublisher $events,
        private ScheduleTaskDeadlines $deadlines,
        private ProjectProjectionAction $projects,
        private Closure $assertAssignment,
    ) {}

    #[\NoDiscard]
    public function execute(CreateTaskFromSourceInput $input, OperationContext $ctx): TasksPayloadOutput
    {
        if ($ctx->idempotencyKey === null) {
            throw TaskRuleViolation::invalidInput('Idempotency-Key is required.');
        }
        $fields = $input->fields();
        $grant = $this->grant($fields, $ctx);
        $digest = $this->origins->digest($input);
        $receipt = $this->access->execute($grant, fn (Connection $db) => $this->origins->replay($db, $grant, $ctx, $digest));
        if (!$receipt) {
            // No locks survive this call. Fence again after the owner has confirmed the exact reference.
            $budget = WireDeadlineBudget::start(min(1500, $ctx->remainingBudgetMs(hrtime(true))));
            $confirmed = $this->origins->confirm($grant, $ctx, $input->source, $budget);
            // Project chat URLs carry a channel UUID. Only the owner can derive the project behind it.
            $project = $input->projectId ?? $confirmed['projectId'];
            if ($project !== $input->projectId) {
                $fields['project_id'] = $project;
                $updated = $this->grant($fields, $ctx);
                foreach (['actorId', 'companyId', 'accessEpoch', 'roleRevision', 'sessionEpoch', 'sessionId', 'assignmentId',
                    'policyEpoch', 'orgScopeEpoch', 'hierarchyEpoch'] as $name) {
                    if ($updated->{$name} !== $grant->{$name}) {
                        throw TaskRuleViolation::denied('authorization_denied', 'Task authorization changed.');
                    }
                }
                $grant = $updated;
            }
            $receipt = $this->access->execute($grant, function (Connection $db) use ($grant, $ctx, $digest, $fields, $project, $budget, $confirmed) {
                if ($existing = $this->origins->replay($db, $grant, $ctx, $digest)) {
                    return $existing;
                }
                if (!$budget->remainingMs()) {
                    throw WireDeadlineBudget::exceeded();
                }
                ($this->assertAssignment)($db, $grant->companyId, $grant->actorId, $fields['assignee_id'], $project);
                $now = new DateTimeImmutable();
                $save = fn () => $this->tasks->create($grant->companyId, $grant->actorId, $fields, $now);
                $task = $project === null ? $save()
                    : $this->projects->withWrite($grant->companyId, $grant->actorId, $project, $save);

                $this->performance->assigned($task, $now);
                foreach (['tsk.task.created', 'tsk.task.assigned'] as $event) {
                    $this->events->publish($event, $task->id, $task->version, ['assignee_id' => $task->assigneeId]);
                }
                $this->deadlines->schedule($task, $now);
                $origin = ($confirmed['source']['kind'] ?? null) === 'canvas'
                    ? ['kind' => 'canvas', 'nodeId' => $confirmed['source']['nodeId'], 'objectId' => $confirmed['source']['objectId']]
                    : ['kind' => 'message', 'space' => $confirmed['source']['space']];
                $output = [
                    'id' => $task->id, 'version' => $task->version,
                    'origin' => $origin,
                ];
                $this->origins->store($db, $grant, $ctx, $digest, $confirmed['source'], $output);
                if (!$budget->remainingMs()) {
                    throw WireDeadlineBudget::exceeded();
                }

                return new OperationResultEnvelope(201, $output);
            });
        }
        if ($receipt->replayed) {
            $this->visibility->requireVisible($receipt->payload['id']);
        }

        return new TasksPayloadOutput($receipt->payload);
    }

    private function grant(array $fields, OperationContext $ctx): PreparedAuthorization
    {
        return $this->access->prepare('tsk.task.create', TaskFieldPaths::forRecord($fields),
            feature: TaskAccess::FEATURE, input: $fields, resource: [
                'company_id' => $ctx->activeCompanyId?->value, 'owner_id' => $fields['assignee_id'],
                'author_id' => $ctx->actorUserId->value, 'assignee_id' => $fields['assignee_id'],
                'department_id' => null, 'pipeline_id' => $fields['project_id'] ?? null, 'stage' => null,
            ]);
    }
}
