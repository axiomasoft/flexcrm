<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Access\Application\Data\RoleMutationCommand;
use FlexCrm\Modules\Access\Application\Data\RoleMutationOutcome;
use FlexCrm\Modules\Access\Application\Ports\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Application\Ports\RoleRepository;
use FlexCrm\Modules\Access\Application\Services\RoleMutationCoordinator;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;

final readonly class RevokeRoleAssignmentAction
{
    public function __construct(
        private RoleMutationCoordinator $coordinator,
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
    ) {}

    public function execute(PreparedAuthorization $auth, RoleMutationCommand $command, string $assignmentId): RoleMutationOutcome
    {
        return $this->coordinator->run(
            $auth,
            $command,
            'revoke',
            false,
            function (object $db, bool $lock) use ($auth, $assignmentId): array {
                $actor = $this->roles->findRole($db, $auth->companyId, $auth->activeRoleId, $lock);
                $assignment = $this->assignments->findAssignment($db, $auth->companyId, $assignmentId, $lock);
                $target = $this->roles->findRole($db, $auth->companyId, $assignment->role_id, $lock, includeArchived: true);

                return [
                    'actor' => $actor,
                    'target' => $target,
                    'matrix' => [],
                    'ceiling' => $target->scope_ceiling,
                    'assignment' => $assignment,
                    'policy' => $this->roles->fetchCurrentEntitlementPolicy($db, $auth->accountId, $auth->policyEpoch, $lock),
                    'actor_matrix' => $this->roles->matrix($db, $actor->id),
                ];
            },
            function (object $db, array $state) use ($auth): array {
                $assignment = $state['assignment'];
                if ($assignment->revoked_at !== null) {
                    return [new RoleMutationOutcome(204), null, null];
                }
                if (!$this->assignments->tryLockUserAccess($db, $assignment->principal_id)) {
                    throw AccessControlProblems::fromCode('command_in_progress', 409, retryable: true);
                }
                $epoch = $this->assignments->revokeAssignment(
                    $db,
                    $assignment->id,
                    $auth->companyId,
                    $assignment->principal_type,
                    $assignment->principal_id,
                );
                $payload = [
                    'company_id' => $auth->companyId,
                    'user_id' => $assignment->principal_id,
                    'role_id' => $state['target']->id,
                    'assignment_id' => $assignment->id,
                    'access_epoch' => $epoch,
                ];

                return [new RoleMutationOutcome(204), $payload, 'access.assignment.revoked'];
            },
        );
    }
}
