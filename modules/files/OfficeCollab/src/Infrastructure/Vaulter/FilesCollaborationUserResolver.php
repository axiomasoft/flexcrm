<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Vaulter\Collaboration\Contracts\HostUserResolver;
use Vaulter\ValueObjects\Access\ActorRef;

final readonly class FilesCollaborationUserResolver implements HostUserResolver
{
    public function __construct(
        private TenantSqlGuard $guard,
        private DatabaseManager $database,
        private SubjectDirectory $subjects,
    ) {}

    public function find(ActorRef $principal): ?Authorizable
    {
        try {
            $scope = $this->guard->context($this->database->connection('pgsql'));
        } catch (LogicException) {
            return null;
        }
        if ($principal->type !== 'org_user' || !is_string($principal->id) || $scope->actorId !== $principal->id
            || $scope->scopeId === null || $scope->activeRoleId === null
            || $this->subjects->departments($scope->scopeId, $principal->id, $scope->activeRoleId) === null) {
            return null;
        }

        return new CollaborationUser()->forceFill(['id' => $principal->id]);
    }
}
