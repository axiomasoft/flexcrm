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

final readonly class GrantRoleAssignmentAction
{
    public function __construct(
        private RoleMutationCoordinator $coordinator,
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
    ) {}

    public function execute(PreparedAuthorization $auth, RoleMutationCommand $command, string $roleId, array $input): RoleMutationOutcome
    {
        return $this->coordinator->run(
            $auth,
            $command,
            'grant',
            true,
            function (object $db, bool $lock) use ($auth, $roleId): array {
                $actor = $this->roles->findRole($db, $auth->companyId, $auth->activeRoleId, $lock);
                $target = $this->roles->findRole($db, $auth->companyId, $roleId, $lock);

                return [
                    'actor' => $actor,
                    'target' => $target,
                    'matrix' => $this->roles->matrix($db, $target->id),
                    'ceiling' => $target->scope_ceiling,
                    'assignment' => null,
                    'policy' => $this->roles->fetchCurrentEntitlementPolicy($db, $auth->accountId, $auth->policyEpoch, $lock),
                    'actor_matrix' => $this->roles->matrix($db, $actor->id),
                ];
            },
            function (object $db, array $state) use ($auth, $command, $input): array {
                $user = $input['user_id'];
                if (!$this->assignments->tryLockUserAccess($db, $user)) {
                    throw AccessControlProblems::fromCode('command_in_progress', 409, retryable: true);
                }
                $department = $input['department_id'] ?? null;
                $this->assignments->assertActiveMemberAndDepartment($db, $auth->companyId, $user, $department);
                $epoch = $this->assignments->insertAssignment(
                    $db,
                    $command->operationId,
                    $auth->companyId,
                    'user',
                    $user,
                    $state['target']->id,
                    $department,
                    $auth->principalId,
                    $input['is_default'] ?? false,
                );
                $payload = [
                    'company_id' => $auth->companyId,
                    'user_id' => $user,
                    'role_id' => $state['target']->id,
                    'assignment_id' => $command->operationId,
                    'access_epoch' => $epoch,
                ];

                return [new RoleMutationOutcome(201, $payload), $payload, 'access.assignment.granted'];
            },
        );
    }
}
