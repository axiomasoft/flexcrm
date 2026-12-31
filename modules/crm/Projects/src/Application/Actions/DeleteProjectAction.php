<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexCrm\Modules\Projects\Application\Dtos\DeleteProjectInput;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectsPayloadOutput;

use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'projects.project.delete', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Delete a project')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/tasks/projects/{id}', successStatus: 204)]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class DeleteProjectAction
{
    public function __construct(private ProjectWorkspaceAction $projects) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] DeleteProjectInput $in, OperationContext $ctx): ProjectsPayloadOutput
    {
        $this->projects->change($ctx, strtolower($in->id), 'delete', [], null);

        return new ProjectsPayloadOutput([]);
    }
}
