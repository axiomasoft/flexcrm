<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dependency\Actions\LinkTaskDependencyAction;
use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskDependencyInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Domain\Dependency\DependencyType;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
