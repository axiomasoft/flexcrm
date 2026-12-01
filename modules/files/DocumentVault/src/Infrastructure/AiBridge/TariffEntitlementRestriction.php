<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Ai\Core\Data\CallContext;

final readonly class TariffEntitlementRestriction
{
    public const FEATURE = 'vaulter.ai.enabled';
    public const EXEMPTS_SUPER_ADMIN = false;

    public function __construct(private OfficeAccessAuthority $authority) {}

    public function assert(OfficePrincipal $principal, CallContext $context): void
    {
        $scope = $principal->scope;
        if ($context !== $principal->context || !$scope->verifyBinding || $scope->binding === null
            || $scope->gucPrefix !== 'flexcrm' || $scope->scopeGucNoun !== 'company'
            || $scope->scopeId !== $context->tenantId || $scope->actorId === null
            || $scope->scopeMode->isSystem() || $scope->activeRoleId === null
            || $scope->activeRoleSlug === null
            || strtolower(str_replace(['_', '-'], '', $scope->activeRoleSlug)) === 'superadmin'
            || !$this->authority->entitled($principal, self::FEATURE)) {
            throw new AccessDeniedHttpException('office_ai_forbidden');
        }
    }
}
