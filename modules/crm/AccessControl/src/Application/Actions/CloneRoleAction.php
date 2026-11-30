<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Actions;

use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationCommand;
use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationOutcome;
use FlexCrm\Modules\AccessControl\Application\Ports\RoleRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\Services\RoleMutationCoordinator;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;

final readonly class CloneRoleAction
{
    public function __construct(
        private RoleMutationCoordinator $coordinator,
        private RoleRepositoryPort $roles,
    ) {}

    public function execute(PreparedAuthorization $auth, RoleMutationCommand $command, string $sourceRoleId, array $input): RoleMutationOutcome
    {
        return $this->coordinator->run(
            $auth,
            $command,
            'clone',
            true,
            function (object $db, bool $lock) use ($auth, $sourceRoleId, $input): array {
                $actor = $this->roles->findRole($db, $auth->companyId, $auth->activeRoleId, $lock);
                $target = $this->roles->findRole($db, $auth->companyId, $sourceRoleId, $lock);

                return [
                    'actor' => $actor,
                    'target' => $target,
                    'matrix' => $this->roles->matrix($db, $target->id),
                    'ceiling' => $input['scope_ceiling'] ?? $target->scope_ceiling,
                    'assignment' => null,
                    'policy' => $this->roles->fetchCurrentEntitlementPolicy($db, $auth->accountId, $auth->policyEpoch, $lock),
                    'actor_matrix' => $this->roles->matrix($db, $actor->id),
                ];
            },
            function (object $db, array $state) use ($auth, $command, $input): array {
                $role = $state['target'];
                $id = $command->operationId;
                $this->roles->insertClonedRole(
                    $db,
                    $id,
                    $auth->companyId,
                    $input['code'],
                    $input['name'],
                    $state['ceiling'],
                    $role->id,
                    max((int) $role->hierarchy_rank, (int) $state['actor']->hierarchy_rank),
                );
                $this->roles->replacePermissions($db, $id, $auth->companyId, $state['ceiling'], $state['matrix'], false);
                $meta = $this->roles->bumpRoleHoldersAndActorEpoch($db, $auth->companyId, $id, $auth->principalType, $auth->principalId, false);
                $payload = ['company_id' => $auth->companyId, 'role_id' => $id, 'role_revision' => $meta['role_revision'], 'access_epoch' => $meta['access_epoch']];

                return [new RoleMutationOutcome(201, $payload), $payload, 'access.role.created'];
            },
        );
    }
}
