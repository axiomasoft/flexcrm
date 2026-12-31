<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexCrm\Modules\Projects\Application\Dtos\ProjectMembershipInput;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectsPayloadOutput;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
