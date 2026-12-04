<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class RevokeRoleInput
{
    public function __construct(
        public string $assignmentId,
        public string $reason = 'admin_revoked',
    ) {}
}

final readonly class RevokeRoleOutput
{
    public function __construct(
        public string $assignmentId,
        public string $targetUserId,
        public string $roleId,
        public int $invalidatedSessions,
        public int $newRoleEpoch,
    ) {}
}

#[Operation(
    id: 'access.assignments.revoke_role',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Revoke a user role assignment with anti-lockout enforcement and session invalidation.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/access/assignments/{assignmentId}/revoke')]
#[ExposeMcp(
    name: 'access_revoke_role',
    description: 'Revoke a role assignment from a user while protecting against last-owner lockout.',
    destructiveHint: true,
)]
#[RequiresPermission('access.assignments.manage')]
final readonly class RevokeRoleAction
{
    public function __construct(
        private RoleAssignmentRepository $assignments,
        private RoleRepository $roles,
        private ?ActiveRoleSessionRepository $sessions = null,
        private ?EpochFenceRepository $epochFence = null,
    ) {}

    #[\NoDiscard]
    public function execute(RevokeRoleInput $in, OperationContext $ctx): RevokeRoleOutput
    {
        $accountId = $ctx->accountId->value;
        $assignment = $this->assignments->findById($accountId, $in->assignmentId);
        if ($assignment === null || !$assignment['is_active']) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'access.assignment_not_found',
                detail: sprintf('Active role assignment "%s" was not found.', $in->assignmentId),
                context: ['assignment_id' => $in->assignmentId],
            );
        }

        $role = $this->roles->findById($accountId, $assignment['role_id']);
        if ($role !== null && $role['archetype'] === CompiledPermissionCatalog::ARCHETYPE_ACCOUNT_OWNER) {
            $ownerCount = $this->assignments->countActiveOwnershipHolders($accountId);
            if ($ownerCount <= 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'access.anti_lockout_denied',
                    detail: 'Cannot revoke the last remaining Account Owner assignment in the account.',
                    context: ['assignment_id' => $assignment['id'], 'role_id' => $role['id']],
                );
            }
        }

        $this->assignments->deactivateAssignment($accountId, $assignment['id']);

        $invalidated = $this->sessions !== null
            ? $this->sessions->invalidateForRole($accountId, $assignment['role_id'])
            : 0;

        $newRoleEpoch = $this->epochFence !== null
            ? $this->epochFence->bumpRoleEpoch($accountId, $assignment['user_id'])
            : 2;

        return new RevokeRoleOutput(
            assignmentId: $assignment['id'],
            targetUserId: $assignment['user_id'],
            roleId: $assignment['role_id'],
            invalidatedSessions: $invalidated,
            newRoleEpoch: $newRoleEpoch,
        );
    }
}
