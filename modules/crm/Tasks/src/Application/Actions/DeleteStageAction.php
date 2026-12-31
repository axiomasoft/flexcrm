<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\DeletePlanningRecordInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningRecordService;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.stage.delete', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Delete a task board stage')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/tasks/stages/{id}', successStatus: 204)]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class DeleteStageAction
{
    public function __construct(private PlanningRecordService $service) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] DeletePlanningRecordInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $this->service->delete(PlanningResource::Stage, strtolower($in->id));

        return new TasksPayloadOutput([]);
    }
}
