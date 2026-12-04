<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Contracts\DependencyGraphRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\TaskDependency;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetTaskDependencyGraphInput
{
    public function __construct(
        #[FromRoute('taskId')]
        public string $taskId,
    ) {}
}

final readonly class TaskDependencyEdgeOutput
{
    public function __construct(
        public string $dependencyId,
        public string $predecessorTaskId,
        public string $successorTaskId,
        public string $dependencyType,
        public int $lagWorkMinutes,
    ) {}
}

final readonly class GetTaskDependencyGraphOutput
{
    /**
     * @param list<TaskDependencyEdgeOutput> $edges
     */
    public function __construct(
        public string $taskId,
        public array $edges,
    ) {}
}

#[Operation(
    id: 'tasks.dependencies.get_graph',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Get FS/SS/FF/SF dependency DAG edges and lag_work_minutes for a task',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/{taskId}/dependencies')]
#[ExposeWire(path: '/internal/v1/tasks/dependencies/get-graph', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'tasks_get_dependency_graph',
    description: 'Read FS/SS/FF/SF dependency edges and workday lag_work_minutes for a task.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.dependencies.enabled')]
#[RequiresPermission('tasks.task.view', resourceParam: 'taskId', entityType: 'tasks.task')]
final readonly class GetTaskDependencyGraphQuery
{
    public function __construct(
        private DependencyGraphRepository $dependencies,
    ) {}

    #[\NoDiscard]
    public function execute(GetTaskDependencyGraphInput $in, OperationContext $ctx): GetTaskDependencyGraphOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Reading task dependency graph requires an active company.',
        );

        $taskId = strtolower(trim($in->taskId));
        $edges = array_map(
            static fn (TaskDependency $edge): TaskDependencyEdgeOutput => new TaskDependencyEdgeOutput(
                dependencyId: $edge->id,
                predecessorTaskId: $edge->predecessorTaskId,
                successorTaskId: $edge->successorTaskId,
                dependencyType: $edge->dependencyType->value,
                lagWorkMinutes: $edge->lagWorkMinutes->minutes,
            ),
            $this->dependencies->listByTask($companyId, $taskId),
        );

        return new GetTaskDependencyGraphOutput(
            taskId: $taskId,
            edges: $edges,
        );
    }
}
