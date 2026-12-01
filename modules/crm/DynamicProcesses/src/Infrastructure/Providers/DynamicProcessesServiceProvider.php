<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Infrastructure\Providers;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\AbsenceLookup;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\ApproverDirectory;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\DbDagWorkflowRuntime;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\DbDagWorkflowSignals;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowEvents;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowTransitions;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\Services\WorkflowWakeupAdmission;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\Services\WorkflowWakeupHandler;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\WorkflowWakeups;
use FlexCrm\Modules\DynamicProcesses\Contracts\DynamicProcessesVerticalRegistryContract;
use FlexCrm\Modules\DynamicProcesses\Contracts\SafeExprEvaluatorPort;
use FlexCrm\Modules\DynamicProcesses\Contracts\WorkflowRuntimePort;
use FlexCrm\Modules\DynamicProcesses\Contracts\WorkflowSignalPort;
use FlexCrm\Modules\DynamicProcesses\Domain\Expression\SafeExprEvaluator;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord;
use FlexCrm\Modules\DynamicProcesses\Domain\Template\DefaultVerticalRegistry;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\ApproverResolution\AttendanceAbsenceLookup;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Outbox\OutboxWorkflowEvents;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Outbox\DeactivationWakeupPublisher;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Repositories\PgApproverDirectory;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Repositories\PgWorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Repositories\PgWorkflowWakeups;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\StateMachine\WorkflowStateMachine;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\Tasks\Application\Wakeup\Services\WakeupDispatcher;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry as Wakeup;
use Illuminate\Support\ServiceProvider;

final class DynamicProcessesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([
            WorkflowRepository::class => PgWorkflowRepository::class,
            WorkflowTransitions::class => WorkflowStateMachine::class,
            WorkflowEvents::class => OutboxWorkflowEvents::class,
            WorkflowWakeups::class => PgWorkflowWakeups::class,
            ApproverDirectory::class => PgApproverDirectory::class,
            AbsenceLookup::class => AttendanceAbsenceLookup::class,
            SafeExprEvaluatorPort::class => SafeExprEvaluator::class,
            WorkflowRuntimePort::class => DbDagWorkflowRuntime::class,
            WorkflowSignalPort::class => DbDagWorkflowSignals::class,
        ] as $port => $adapter) {
            $this->app->bind($port, $adapter);
        }
        $this->app->bindIf(DynamicProcessesVerticalRegistryContract::class, DefaultVerticalRegistry::class);
        foreach ([
            Wakeup::ApprovalSla, Wakeup::ApprovalEscalate, Wakeup::IncidentRetry,
            Wakeup::TimerFire, Wakeup::DeactivatedReroute, Wakeup::StepResume,
        ] as $type) {
            $key = WorkflowWakeupHandler::class.':'.$type->value;
            $this->app->bind($key, static fn ($app) => $app->makeWith(WorkflowWakeupHandler::class, ['registeredType' => $type]));
            $this->app->tag($key, 'crm.processes.wakeup_handlers');
        }
        $this->app->when(WakeupDispatcher::class)->needs('$handlers')->give(
            static fn ($app): iterable => $app->make(WorkflowWakeupAdmission::class)
                ->handlers($app->tagged('crm.tasks.wakeup_handlers'), $app->tagged('crm.processes.wakeup_handlers')),
        );
        $this->app->extend(OrgOutboxPort::class, static fn (OrgOutboxPort $outbox, $app): OrgOutboxPort =>
            new DeactivationWakeupPublisher($outbox, $app->make(ScopedDatabasePort::class), $app->make(WorkflowWakeups::class)));
    }
    public function boot(TenantSqlGuard $guard): void
    {
        foreach (WorkflowRecord::cases() as $record) {
            foreach (['tenant', 'tenant_queue'] as $connection) {
                $guard->register($connection, 'tasks', $record->value, 'company_id');
            }
        }
        $this->loadRoutesFrom(__DIR__.'/../Persistence/Http/process-routes.php');
    }
}
