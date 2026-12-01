<?php

declare(strict_types=1);

namespace DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesAclActor;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\AzGuard\Contracts\SubjectEnumerator;
use Vaulter\Drive\Access\ValueObjects\Subject;

final readonly class FlexCrmSubjectEnumerator implements SubjectEnumerator
{
    public function __construct(private FilesAclActor $actorScope, private SubjectDirectory $directory) {}

    public function subjectsFor(Authorizable $actor): array
    {
        $scope = $this->actorScope->scope($actor);
        if ($scope === null) {
            return [];
        }

        $departments = $this->directory->departments($scope->scopeId, $scope->actorId, $scope->activeRoleId);
        if ($departments === null) {
            return [];
        }

        return [
            Subject::make('org_user', $scope->actorId),
            Subject::make('acc_role', $scope->activeRoleId),
            Subject::make('org_company', $scope->scopeId),
            ...array_map(static fn (string $id): Subject => Subject::make('org_department', $id), $departments),
        ];
    }
}
