<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Domain;

use FlexChassis\Kernel\Scope\ScopeContext;
use InvalidArgumentException;

/** Constructed at the authenticated HTTP boundary from a verified session or current token identity. */
final readonly class RealtimePrincipal
{
    public string $userKey;
    public string $accountHex;

    public function __construct(public ScopeContext $scope, string $session)
    {
        if (!$scope->verifyBinding || $scope->binding?->recoveryGeneration === null || $scope->gucPrefix !== 'flexcrm'
            || $scope->scopeGucNoun !== 'company' || $scope->scopeMode->isSystem()
            || !in_array($scope->scopeId, $scope->visibleScopeIds, true)
            || $scope->actorId === null || $scope->scopeId === null || $scope->activeRoleId === null) {
            throw new InvalidArgumentException('A verified actor and tenant are required.');
        }
        $this->accountHex = str_replace('-', '', $scope->accountId);
        $this->userKey = RealtimeUserKey::make($scope->accountId, $scope->actorId, $session);
    }
}
