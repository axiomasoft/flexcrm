<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexCrm\Modules\Projects\Application\Dtos\ProjectMembershipInput;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectsPayloadOutput;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'projects.project.change_membership', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Change project membership')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/projects/{id}/members')]
#[RequiresPermission('projects.member.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class ChangeProjectMembershipAction
{
    public function __construct(private ProjectWorkspaceAction $workspace) {}

    #[\NoDiscard]
    public function execute(ProjectMembershipInput $in, OperationContext $ctx): ProjectsPayloadOutput
    {
        $result = $this->workspace->change($ctx, strtolower($in->id), 'membership', [
            'user_id' => strtolower($in->userId), 'role' => $in->role, 'action' => $in->action,
        ], $in->expectedVersion);

        return new ProjectsPayloadOutput($result);
    }
}
