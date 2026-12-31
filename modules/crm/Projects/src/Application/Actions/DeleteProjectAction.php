<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexCrm\Modules\Projects\Application\Dtos\DeleteProjectInput;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectsPayloadOutput;

use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
