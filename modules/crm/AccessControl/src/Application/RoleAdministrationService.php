<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application;

use FlexCrm\Modules\AccessControl\Application\Actions\ArchiveRoleAction;
use FlexCrm\Modules\AccessControl\Application\Actions\CloneRoleAction;
use FlexCrm\Modules\AccessControl\Application\Actions\GrantRoleAssignmentAction;
use FlexCrm\Modules\AccessControl\Application\Actions\ListAssignmentsAction;
use FlexCrm\Modules\AccessControl\Application\Actions\ListRolesAction;
use FlexCrm\Modules\AccessControl\Application\Actions\RevokeRoleAssignmentAction;
use FlexCrm\Modules\AccessControl\Application\Actions\UpdateRolePermissionsAction;
use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationCommand;
use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationOutcome;
use FlexCrm\Modules\AccessControl\Application\Ports\RoleRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\Services\RoleAntiEscalationGuard;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use InvalidArgumentException;

final readonly class RoleAdministrationService
{
    public function __construct(
        private AccessPipelinePort $pipeline,
        private RoleRepositoryPort $roleRepository,
        private ListRolesAction $listRoles,
        private ListAssignmentsAction $listAssignments,
        private CloneRoleAction $cloneRole,
        private UpdateRolePermissionsAction $updatePermissions,
        private ArchiveRoleAction $archiveRole,
        private GrantRoleAssignmentAction $grantAssignment,
        private RevokeRoleAssignmentAction $revokeAssignment,
    ) {}

    public function roles(array $fields, ?string $id = null): array
    {
        return $this->listRoles->execute($fields, $id);
    }

    public function assignments(array $fields, int $limit, ?string $after): array
    {
        return $this->listAssignments->execute($fields, $limit, $after);
    }

    public function authorizeChange(string $operation): PreparedAuthorization
    {
        $capability = in_array($operation, ['grant', 'revoke'], true) ? 'access.assignment.manage' : 'access.role.manage';

        return $this->pipeline->prepare($capability, [], input: []);
    }

    public function change(PreparedAuthorization $auth, RoleMutationCommand $command, string $operation, string $id, array $input): RoleMutationOutcome
    {
        return match ($operation) {
            'clone' => $this->cloneRole->execute($auth, $command, $id, $input),
            'permissions' => $this->updatePermissions->execute($auth, $command, $id, $input),
            'archive' => $this->archiveRole->execute($auth, $command, $id),
            'grant' => $this->grantAssignment->execute($auth, $command, $id, $input),
            'revoke' => $this->revokeAssignment->execute($auth, $command, $id),
            default => throw new InvalidArgumentException('Unknown role administration operation.'),
        };
    }

    public function matrix(object $db, string $roleId): array
    {
        return $this->roleRepository->matrix($db, $roleId);
    }

    public static function assertMutable(bool $system, bool $active, bool $editing): void
    {
        RoleAntiEscalationGuard::assertMutable($system, $active, $editing);
    }

    public static function assertHierarchy(int $actorRank, int $targetRank): void
    {
        RoleAntiEscalationGuard::assertHierarchy($actorRank, $targetRank);
    }

    public static function assertCeilings(string $actorCeiling, string $targetCeiling, array $actor, array $target, array $licensed): void
    {
        RoleAntiEscalationGuard::assertCeilings($actorCeiling, $targetCeiling, $actor, $target, $licensed);
    }
}
