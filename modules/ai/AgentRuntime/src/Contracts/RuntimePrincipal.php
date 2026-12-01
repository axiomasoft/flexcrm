<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

use FlexChassis\Kernel\Scope\ScopeContext;
use InvalidArgumentException;

final readonly class RuntimePrincipal
{
    public function __construct(public ScopeContext $scope, public int $policyEpoch, public int $tariffEpoch)
    {
        if (!$scope->verifyBinding || $scope->binding === null || $scope->scopeGucNoun !== 'company'
            || $scope->scopeMode->isSystem() || $scope->scopeId === null || $scope->actorId === null
            || $scope->activeRoleId === null || $policyEpoch < 0 || $tariffEpoch < 0) {
            throw new InvalidArgumentException('A verified company and active role are required.');
        }
    }

    public function company(): string { return (string) $this->scope->scopeId; }
    public function actor(): string { return (string) $this->scope->actorId; }
    public function role(): string { return (string) $this->scope->activeRoleId; }
}
