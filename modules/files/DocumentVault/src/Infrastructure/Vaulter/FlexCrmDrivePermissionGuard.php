<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\AzGuard\Contracts\AzGuardGuard;

final readonly class FlexCrmDrivePermissionGuard implements AzGuardGuard
{
    public function __construct(private FilesAclActor $actorScope) {}

    public function hasScopedPermission(Authorizable $actor, string $permission, object $entity): bool
    {
        return false;
    }

    public function hasPermissionIn(Authorizable $actor, string $contextType, int|string $contextId, string $permission): bool
    {
        $scope = $this->actorScope->scope($actor);
        if ($scope === null) {
            return false;
        }

        if ($actor->can('office_files.compliance.break_glass')) {
            return in_array($permission, ['documents.view', 'documents.download'], true);
        }

        if ($permission === 'documents.create' && $actor->can('office_files.documents.create')) {
            return true;
        }

        // Workspace permissions for ordinary company, department and entity
        // participants are represented exclusively by node grants.
        return $contextType === 'org_user' && (string) $contextId === $scope->actorId;
    }
}
