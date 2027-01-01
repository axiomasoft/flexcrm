<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Wakeups\Services;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use Flex\Kernel\Database\ScopedDatabasePort;
use Flex\Kernel\Entitlements\TariffGatePort;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Wire\WireError;
use LogicException;

final readonly class WorkflowWakeupAdmission
{
    public function __construct(private ScopedDatabasePort $database, private TariffGatePort $tariff) {}

    public function handlers(iterable $general, iterable $workflows): iterable
    {
        // Iteration happens inside the verified tenant and before the dispatcher claims leases.
        yield from $general;
        if ($this->allows()) {
            yield from $workflows;
        }
    }

    private function allows(): bool
    {
        $this->assertTransactionClosed();
        $scope = $this->database->run(fn (): ScopeContext => $this->database->scope());
        $this->assertTransactionClosed();
        if ($scope->binding?->recoveryGeneration === null) {
            return false;
        }
        try {
            return $this->tariff->withinRequest(static fn (TariffGatePort $tariff): bool =>
                $tariff->hasFeature($scope->accountId, TaskEntitlements::DYNAMIC_WORKFLOWS, true)
                && $tariff->hasFeature($scope->accountId, 'tasks.approvals', true));
        } catch (WireError) {
            // Unverified entitlements leave workflow wakeups pending.
            return false;
        }
    }

    private function assertTransactionClosed(): void
    {
        if ($this->database->isActive()) {
            throw new LogicException('Wakeup entitlement admission requires transaction level zero.');
        }
    }
}
