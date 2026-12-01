<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Outbox;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Tasks\Application\Kpi\Actions\ReadTaskPerformanceAction;
use FlexCrm\Modules\Tasks\Application\Kpi\Ports\PerformanceRepository;
use FlexCrm\Modules\Tasks\Application\Kpi\Services\TaskPerformanceProjector;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;

final readonly class ReconcileTaskPerformanceWakeupHandler implements WakeupHandlerInterface
{
    public function __construct(private PerformanceRepository $performance) {}

    public function type(): WakeupTypeRegistry
    {
        return WakeupTypeRegistry::KpiReconcile;
    }

    public function handle(ConnectionInterface $db, ScopeContext $scope, WakeupContext $lease): WakeupOutcome
    {
        $day = $lease->wakeup->payload->stat_date ?? TaskPerformanceProjector::utcDay($lease->wakeup->dueAt);
        if (is_string($day)) {
            $this->performance->reconcile($db, $lease->companyId, ReadTaskPerformanceAction::date($day)->format('Y-m-d'));
        }

        return WakeupOutcome::Done;
    }
}
