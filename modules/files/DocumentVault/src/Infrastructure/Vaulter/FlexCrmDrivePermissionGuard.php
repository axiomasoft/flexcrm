<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\AzGuard\Contracts\AzGuardGuard;

final readonly class FlexCrmDrivePermissionGuard implements AzGuardGuard
{
    public function __construct(private FilesAclActor $actorScope) {}

    /** Veto before Vaulter unions grants, including for single and batch node reads. */
    public function admits(
        Authorizable $actor,
        AccessScope $access,
        SubjectDirectory $directory,
        FlexCrmVaulterTenantResolver $tenants,
    ): bool
    {
        $scope = $this->actorScope->scope($actor);

        return $actor instanceof FilesDrivePrincipal && $actor->can(FilesDrivePrincipal::READ)
            && $scope !== null && $scope->scopeId === $access->tenantId
            && $directory->departments($scope->scopeId, $scope->actorId, $scope->activeRoleId) !== null
            && $tenants->admitsDrive($access->profile, $access->driveOwner->type, (string) $access->driveOwner->id, $scope->actorId);
    }

    public function hasScopedPermission(Authorizable $actor, string $permission, object $entity): bool
    {
        return false;
    }

    public function hasPermissionIn(Authorizable $actor, string $contextType, int|string $contextId, string $permission): bool
    {
        $scope = $this->actorScope->scope($actor);

        // Creating a personal document never conveys drive-wide read access.
        return $scope !== null && $contextType === 'org_user' && (string) $contextId === $scope->actorId
            && $permission === 'documents.create' && $actor->can('office_files.documents.create');
    }
}
