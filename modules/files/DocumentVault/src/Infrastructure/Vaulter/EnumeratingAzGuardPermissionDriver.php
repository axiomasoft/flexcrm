<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\AzGuard\AzGuardPermissionDriver;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Decision;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use Vaulter\Drive\Enums\Access\Effect;

/**
 * Decorates Vaulter's non-enumerating AzGuardPermissionDriver with FlexCRM's
 * projected subject enumerator so drive node grants can match role/org subjects.
 */
final readonly class EnumeratingAzGuardPermissionDriver implements PermissionDriver
{
    public function __construct(
        private AzGuardPermissionDriver $inner,
        private RequireProjectedSubjects $enumerator,
        private FlexCrmDrivePermissionGuard $guard,
        private SubjectDirectory $directory,
        private FlexCrmVaulterTenantResolver $tenants,
    ) {}

    public function resolve(Subject $subject, Authorizable $actor, AccessScope $scope): ?Decision
    {
        return $this->inner->resolve($subject, $actor, $scope);
    }

    public function override(Authorizable $actor, AccessScope $scope): ?Effect
    {
        return $this->guard->admits($actor, $scope, $this->directory, $this->tenants) ? $this->inner->override($actor, $scope) : Effect::Deny;
    }

    /**
     * @return list<Subject>
     */
    public function subjectsFor(Authorizable $actor): array
    {
        return array_values($this->enumerator->subjectsFor($actor));
    }

    public function canCreateIn(Authorizable $actor, AccessScope $scope): bool
    {
        return $this->guard->admits($actor, $scope, $this->directory, $this->tenants) && $this->inner->canCreateIn($actor, $scope);
    }
}
