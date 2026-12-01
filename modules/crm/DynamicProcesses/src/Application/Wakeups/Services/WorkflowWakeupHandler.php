<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Wakeups\Services;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry as Wakeup;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class WorkflowWakeupHandler implements WakeupHandlerInterface
{
    public function __construct(private Wakeup $registeredType, private DagWakeups $dag, private ApprovalWakeups $approval) {}

    public function type(): Wakeup
    {
        return $this->registeredType;
    }

    public function handle(ConnectionInterface $db, ScopeContext $scope, WakeupContext $lease): WakeupOutcome
    {
        if ($db->transactionLevel() !== 1 || $scope->scopeId !== $lease->companyId || $this->registeredType !== $lease->wakeup->type) {
            throw new LogicException('Workflow wakeups require the leased company transaction.');
        }
        $actor = new WorkflowActor($scope->accountId, $lease->companyId);
        $handled = match ($this->registeredType) {
            Wakeup::ApprovalSla, Wakeup::ApprovalEscalate => $this->approval->handle($db, $actor, $lease),
            Wakeup::DeactivatedReroute => $this->approval->rerouteBatch($db, $actor, $lease),
            Wakeup::StepResume, Wakeup::TimerFire, Wakeup::IncidentRetry => $this->dag->handle($db, $actor, $lease),
            default => throw new LogicException('Unsupported workflow wakeup type.'),
        };

        return $handled ? WakeupOutcome::Done : WakeupOutcome::Obsolete;
    }
}
