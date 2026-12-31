<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Application\Services\AclEpochDeltaPublisher;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectMemberRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\ValueObjects\ProjectPrincipalUrn;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(
    id: 'projects.members.manage',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Add, update, or remove a project member, atomically bump acl_epoch, and sync Principal-Group URN delta',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/projects/{projectId}/members')]
#[ExposeWire(path: '/internal/v1/projects/members/manage', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'projects_manage_members',
    description: 'Manage project workspace members (upsert or remove) with HITL confirmation, atomic acl_epoch bump, and O(1) Principal-Group URN sync.',
)]
#[RequiresPermission('projects.member.manage', resourceParam: 'projectId', entityType: 'projects.project')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'projects.core.enabled')]
final readonly class ManageProjectMembersAction
{
    public function __construct(
        private ProjectRepository $projects,
        private ProjectMemberRepository $members,
        private AclEpochDeltaPublisher $deltaPublisher,
        private ?ProjectWorkspaceAction $workspace = null,
    ) {}

    #[\NoDiscard]
    public function execute(ManageProjectMembersInput $in, OperationContext $ctx): ManageProjectMembersOutput
    {
        $projectId = strtolower(trim($in->projectId));
        $userId = strtolower(trim($in->userId));
        $mutation = strtolower(trim($in->mutation));
        if (! in_array($mutation, ['upsert', 'add', 'remove'], true)) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_member_mutation',
                'Member mutation must be one of: add, upsert, remove.',
            );
        }

        if ($this->workspace !== null) {
            $role = ProjectPrincipalUrn::normalizeToDatabaseRole($in->projectRole);
            if ($in->requiredAppSeat !== null || ($role === 'external_guest' && $in->guestScope !== 'assigned_or_followed_only')) {
                throw new DomainProblem(ProblemCategory::Authorization, 'projects.guest_scope_denied', 'Unsupported membership restriction.');
            }
            $result = $this->workspace->change($ctx, $projectId, 'legacy_membership', [
                'user_id' => $userId, 'action' => $mutation, 'role' => $role,
            ], null);

            return new ManageProjectMembersOutput($projectId, $userId, $mutation,
                ProjectPrincipalUrn::forProjectRole($projectId, $role)->value, $result['acl_epoch']);
        }

        throw new DomainProblem(ProblemCategory::Conflict, 'projects.canonical_command_required',
            'Submit this command through /api/v1/tasks/projects.');
    }
}
