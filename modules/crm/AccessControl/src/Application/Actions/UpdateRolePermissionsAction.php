<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Actions;

use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationCommand;
use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationOutcome;
use FlexCrm\Modules\AccessControl\Application\Ports\RoleRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\Services\RoleMutationCoordinator;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;

final readonly class UpdateRolePermissionsAction
{
    public function __construct(
        private RoleMutationCoordinator $coordinator,
        private RoleRepositoryPort $roles,
    ) {}

    public function execute(PreparedAuthorization $auth, RoleMutationCommand $command, string $roleId, array $input): RoleMutationOutcome
    {
        return $this->coordinator->run(
            $auth,
            $command,
            'permissions',
            true,
            function (object $db, bool $lock) use ($auth, $roleId, $input): array {
                $actor = $this->roles->findRole($db, $auth->companyId, $auth->activeRoleId, $lock);
                $target = $this->roles->findRole($db, $auth->companyId, $roleId, $lock, write: true);

                return [
                    'actor' => $actor,
                    'target' => $target,
                    'matrix' => array_column($input['permissions'], null, 'permission_key'),
                    'ceiling' => $input['scope_ceiling'] ?? $target->scope_ceiling,
                    'assignment' => null,
                    'policy' => $this->roles->fetchCurrentEntitlementPolicy($db, $auth->accountId, $auth->policyEpoch, $lock),
                    'actor_matrix' => $this->roles->matrix($db, $actor->id),
                ];
            },
            function (object $db, array $state) use ($auth): array {
                $id = $state['target']->id;
                $this->roles->replacePermissions($db, $id, $auth->companyId, $state['ceiling'], $state['matrix'], true);
                $meta = $this->roles->bumpRoleHoldersAndActorEpoch($db, $auth->companyId, $id, $auth->principalType, $auth->principalId, true);
                $payload = ['company_id' => $auth->companyId, 'role_id' => $id, 'role_revision' => $meta['role_revision'], 'access_epoch' => $meta['access_epoch']];

                return [new RoleMutationOutcome(200, $payload), $payload, 'access.role.updated'];
            },
        );
    }
}
