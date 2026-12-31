<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use FlexCrm\Modules\Tasks\Application\Dtos\GetPlanningRecordInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningRecordService;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.sprint.get', mutation: false, summary: 'Get a task sprint by ID')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/sprints/{id}')]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class GetSprintQuery
{
    public function __construct(private PlanningRecordService $service) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] GetPlanningRecordInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return new TasksPayloadOutput($this->service->read(PlanningResource::Sprint, strtolower($in->id)));
    }
}
