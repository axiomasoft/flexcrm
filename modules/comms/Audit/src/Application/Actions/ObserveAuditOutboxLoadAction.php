<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Ports\AuditOutboxLoad;
use FlexCrm\Modules\Audit\Application\Ports\AuditTransportState;
use FlexCrm\Modules\Audit\Domain\AuditScope;
use InvalidArgumentException;

final readonly class ObserveAuditOutboxLoadAction
{
    public function __construct(
        private AuditOutboxLoad $load,
        private AuditTransportState $state,
    ) {}

    public function handle(ScopeContext $scope, int $measuredEps): bool
    {
        AuditScope::requireBound($scope);
        if (!$scope->scopeMode->isSystem() || $measuredEps < 0) {
            throw new InvalidArgumentException('Audit transport sampling requires a maintenance scope and a measured events rate.');
        }
        $age = $this->load->oldestPendingAgeMs($scope);

        return $this->state->observe($scope, $age !== null && $measuredEps > 200,
            $age !== null && $age > 1000);
    }
}
