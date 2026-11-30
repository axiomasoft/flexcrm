<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Actions;

use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationCommand;
use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationOutcome;
use FlexCrm\Modules\AccessControl\Application\Ports\RoleRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\Services\RoleMutationCoordinator;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;

final readonly class ArchiveRoleAction
{
    public function __construct(
        private RoleMutationCoordinator $coordinator,
        private RoleRepositoryPort $roles,
    ) {}

    public function execute(PreparedAuthorization $auth, RoleMutationCommand $command, string $roleId): RoleMutationOutcome
    {
        return $this->coordinator->run(
            $auth,
            $command,
            'archive',
            false,
            function (object $db, bool $lock) use ($auth, $roleId): array {
                $actor = $this->roles->findRole($db, $auth->companyId, $auth->activeRoleId, $lock);
                $target = $this->roles->findRole($db, $auth->companyId, $roleId, $lock, write: true, includeArchived: true);

                return [
                    'actor' => $actor,
                    'target' => $target,
                    'matrix' => [],
                    'ceiling' => $target->scope_ceiling,
                    'assignment' => null,
                    'policy' => $this->roles->fetchCurrentEntitlementPolicy($db, $auth->accountId, $auth->policyEpoch, $lock),
                    'actor_matrix' => $this->roles->matrix($db, $actor->id),
                ];
            },
            function (object $db, array $state) use ($auth): array {
                $role = $state['target'];
                if ($role->is_archived) {
                    return [new RoleMutationOutcome(204), null, null];
                }
                $this->roles->archiveRole($db, $role->id);
                $meta = $this->roles->bumpRoleHoldersAndActorEpoch($db, $auth->companyId, $role->id, $auth->principalType, $auth->principalId, false);
                $payload = ['company_id' => $auth->companyId, 'role_id' => $role->id, 'role_revision' => $meta['role_revision'], 'access_epoch' => $meta['access_epoch']];

                return [new RoleMutationOutcome(204), $payload, 'access.role.archived'];
            },
        );
    }
}
