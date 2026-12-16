<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Workspace;

use FlexCrm\Modules\Collab\Infrastructure\Vaulter\CollaborationUser;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\Collaboration\Contracts\HostUserResolver;
use Vaulter\Drive\Access\Roles\Role;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Decision;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Access\Effect;
use Vaulter\ValueObjects\Access\ActorRef;

/** Request-scoped. The CRM checks project membership and CompanyDisk checks the exact node first. */
final readonly class OfficeAccess implements HostUserResolver, PermissionDriver
{
    public CollaborationUser $user;

    public function __construct(private string $company, string $actor, private string $drive, private bool $write)
    {
        $this->user = (new CollaborationUser)->forceFill(['id' => $actor]);
    }

    public function current(): string
    {
        return $this->company;
    }

    public function find(ActorRef $principal): ?Authorizable
    {
        return $principal->id === $this->user->getKey() && $principal->type === $this->user->getMorphClass() ? $this->user : null;
    }

    public function subjectsFor(Authorizable $actor): array
    {
        return $actor === $this->user ? [Subject::ofModel($this->user)] : [];
    }

    public function override(Authorizable $actor, AccessScope $scope): ?Effect
    {
        return $actor === $this->user && $scope->profile === 'company' && $scope->tenantId === $this->company
            && $scope->driveId === $this->drive ? null : Effect::Deny;
    }

    public function resolve(Subject $subject, Authorizable $actor, AccessScope $scope): ?Decision
    {
        if ($this->override($actor, $scope) || ! $subject->equals(Subject::ofModel($this->user))) {
            return null;
        }

        return new Decision($this->write
            ? new Role('workspace-editor', 1, [Ability::View, Ability::Create, Ability::Edit])
            : new Role('workspace-reader', 1, [Ability::View]));
    }

    public function canCreateIn(Authorizable $actor, AccessScope $scope): bool
    {
        return $this->write && $this->override($actor, $scope) === null;
    }
}
