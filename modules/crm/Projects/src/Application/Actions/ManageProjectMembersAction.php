<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Application\Services\AclEpochDeltaPublisher;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectMemberRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectMember;
use FlexCrm\Modules\Projects\Domain\ValueObjects\ProjectPrincipalUrn;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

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

        $project = $this->projects->findById($projectId);
        if ($project === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'projects.project_not_found', 'Project not found.');
        }
        $project->assertMutable();

        $normalizedDbRole = ProjectPrincipalUrn::normalizeToDatabaseRole($in->projectRole);
        $principalUrn = ProjectPrincipalUrn::forProjectRole($project->id, $normalizedDbRole)->value;
        $previousEpoch = $project->aclEpoch;

        if ($mutation === 'remove') {
            if ($userId === $project->ownerUserId) {
                throw new DomainProblem(
                    ProblemCategory::Conflict,
                    'projects.cannot_remove_primary_owner',
                    'Primary project owner cannot be removed from project membership.',
                );
            }
            $existingMember = $this->members->findMember($project->id, $userId);
            if ($existingMember !== null) {
                $principalUrn = $existingMember->principalUrn()->value;
            }
            $inTxMutation = function () use ($project, $userId): void {
                $this->members->removeMember($project->id, $userId);
            };
        } else {
            $member = new ProjectMember(
                id: UuidV7::generate(),
                projectId: $project->id,
                companyId: $project->companyId,
                userId: $userId,
                projectRole: $normalizedDbRole,
                guestScope: $in->guestScope,
                requiredAppSeat: $in->requiredAppSeat,
            );
            $inTxMutation = function () use ($member): void {
                $this->members->upsertMember($member);
            };
        }

        $idempotencyKey = $ctx->idempotencyKey ?? ('manage-member:'.$ctx->operationId->value);
        $updatedProject = $this->projects->bumpAclEpochWithOutbox(
            projectId: $project->id,
            accountId: $ctx->accountId->value,
            operationId: $ctx->operationId->value,
            idempotencyKey: $idempotencyKey,
            eventType: 'projects.members.changed.v1',
            payloadBuilder: static fn (int $newAclEpoch): array => [
                'events' => ['core.entity.acl_changed.v1', 'projects.members.changed.v1'],
                'project_id' => $project->id,
                'previous_acl_version' => $previousEpoch,
                'new_acl_version' => $newAclEpoch,
                'added_actor_ids' => $mutation === 'remove' ? [] : [$userId],
                'revoked_actor_ids' => $mutation === 'remove' ? [$userId] : [],
                'principal_urn' => $principalUrn,
                'mutation' => $mutation,
                'share_rules_changed' => true,
            ],
            traceparent: $ctx->traceparent,
            inTxMutation: $inTxMutation,
        );

        $this->deltaPublisher->publishDelta([
            'account_id' => $ctx->accountId->value,
            'company_id' => $updatedProject->companyId,
            'project_id' => $updatedProject->id,
            'acl_epoch' => $updatedProject->aclEpoch,
            'previous_acl_epoch' => $previousEpoch,
            'principal_urn' => $principalUrn,
            'mutation' => $mutation,
            'subject_user_id' => $userId,
        ]);

        return new ManageProjectMembersOutput(
            projectId: $updatedProject->id,
            userId: $userId,
            mutation: $mutation,
            principalUrn: $principalUrn,
            aclEpoch: $updatedProject->aclEpoch,
        );
    }
}
