<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dependency\Actions\UnlinkTaskDependencyAction;
use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Dtos\DeleteTaskDependencyInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.dependency.delete', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Unlink a task dependency')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/tasks/{id}/dependencies/{successor}', successStatus: 204)]
#[RequiresPermission(TaskDependencyService::PERMISSION)]
#[RequiresEntitlement(featureKey: 'tasks.recurrence_dependencies_kpi.enabled')]
final readonly class DeleteTaskDependencyAction
{
    public function __construct(private UnlinkTaskDependencyAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] DeleteTaskDependencyInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $this->action->execute(strtolower($in->id), strtolower($in->successor));

        return new TasksPayloadOutput([]);
    }
}
