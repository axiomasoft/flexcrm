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

    public function handle(ScopeContext $scope): bool
    {
        AuditScope::requireBound($scope);
        if (!$scope->scopeMode->isSystem()) {
            throw new InvalidArgumentException('Audit transport sampling requires a worker system scope.');
        }
        $sample = $this->load->sample($scope);

        return $this->state->observe($scope, $sample['published_count'] ?? null,
            ($sample['oldest_pending_age_ms'] ?? 0) > 1000);
    }
}
