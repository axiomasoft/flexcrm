<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexCrm\Modules\Projects\Application\Dtos\DeleteProjectInput;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectsPayloadOutput;
use FlexCrm\Modules\Tasks\Contracts\ProjectRecords;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'projects.project.delete', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Delete a project')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/tasks/projects/{id}', successStatus: 204)]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class DeleteProjectAction
{
    public function __construct(private ProjectRecords $projects) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] DeleteProjectInput $in, OperationContext $ctx): ProjectsPayloadOutput
    {
        $this->projects->deleteProject(strtolower($in->id));

        return new ProjectsPayloadOutput([]);
    }
}
