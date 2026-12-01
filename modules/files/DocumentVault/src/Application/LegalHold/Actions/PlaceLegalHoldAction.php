<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\LegalHold\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldPlacement;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;

final readonly class PlaceLegalHoldAction
{
    public function __construct(private LegalHoldRepository $holds) {}

    public function execute(ScopeContext $scope, Authorizable $actor, LegalHoldPlacement $placement): string
    {
        if (!$actor instanceof Authenticatable || $scope->actorId !== (string) $actor->getAuthIdentifier()
            || $scope->scopeMode->isSystem() || $scope->activeRoleId === null
            || !$actor->can('office_files.legal_hold.place')) {
            throw new AuthorizationException();
        }

        return $this->holds->place($scope, $placement);
    }
}
