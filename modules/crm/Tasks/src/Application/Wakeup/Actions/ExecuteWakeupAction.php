<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Wakeup\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Tasks\Application\Wakeup\WakeupLeasePort;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface;
use FlexCrm\Modules\Tasks\Domain\Wakeup\StaleWakeupLease;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class ExecuteWakeupAction
{
    public function __construct(private WakeupLeasePort $leases) {}

    public function execute(ConnectionInterface $db, ScopeContext $scope, WakeupContext $lease, WakeupHandlerInterface $handler): void
    {
        if ($db->transactionLevel() !== 1 || $scope->scopeId !== $lease->companyId || $handler->type() !== $lease->wakeup->type) {
            throw new LogicException('Wakeup execution requires the matching company transaction and handler.');
        }
        if (!$this->leases->active($db, $lease)) {
            throw new StaleWakeupLease();
        }

        $outcome = $handler->handle($db, $scope, $lease);
        if ($outcome === WakeupOutcome::Retry) {
            throw new LogicException('Wakeup retry requires rolling back handler effects.');
        }
        if (!$this->leases->complete($db, $lease, $outcome)) {
            throw new StaleWakeupLease();
        }
    }
}
