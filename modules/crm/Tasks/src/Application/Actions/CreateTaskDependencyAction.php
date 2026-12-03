<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dependency\Actions\LinkTaskDependencyAction;
use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskDependencyInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Domain\Dependency\DependencyType;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.dependency.create', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Link a dependency between two tasks')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{id}/dependencies', successStatus: 201)]
#[ExposeMcp(name: 'tasks_link_dependency', description: 'Link a dependency edge between predecessor and successor tasks.')]
#[RequiresPermission(TaskDependencyService::PERMISSION)]
#[RequiresEntitlement(featureKey: 'tasks.recurrence_dependencies_kpi.enabled')]
final readonly class CreateTaskDependencyAction
{
    public function __construct(private LinkTaskDependencyAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] CreateTaskDependencyInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $type = DependencyType::tryFrom($in->dependencyType) ?? throw PlanningInputMapper::invalid();
        $edge = $this->action->execute(
            strtolower($in->id),
            PlanningInputMapper::requireUuid($in->successorTaskId),
            $type,
            $in->lagMinutes,
        );

        return new TasksPayloadOutput(['id' => $edge]);
    }
}
