<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use FlexCrm\Modules\Tasks\Application\Dtos\GetPlanningRecordInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningRecordService;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.stage.get', mutation: false, summary: 'Get a task board stage by ID')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/stages/{id}')]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class GetStageQuery
{
    public function __construct(private PlanningRecordService $service) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] GetPlanningRecordInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return new TasksPayloadOutput($this->service->read(PlanningResource::Stage, strtolower($in->id)));
    }
}
