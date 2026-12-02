<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Domain;

use FlexChassis\Kernel\Scope\ScopeContext;

/** Request attribute issued by the trusted authentication and active-role policy boundary. */
final readonly class ActiveAuditRole
{
    /** @param list<string> $permissions Permissions evaluated specifically for $roleId in $scope. */
    public function __construct(public ScopeContext $scope, public string $roleId, private array $permissions)
    {
        AuditScope::requireBound($scope);
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return $this->permissions;
    }

    public function mayView(): bool
    {
        return !$this->scope->scopeMode->isSystem()
            && AuditRedactor::uuid($this->scope->actorId)
            && AuditRedactor::uuid($this->roleId)
            && $this->scope->activeRoleId === $this->roleId
            && in_array('audit.log.view', $this->permissions, true);
    }
}
