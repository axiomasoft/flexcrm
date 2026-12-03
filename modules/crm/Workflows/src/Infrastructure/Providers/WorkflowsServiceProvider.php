<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Providers;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Workflows\Application\Approval\AbsenceLookup;
use FlexCrm\Modules\Workflows\Application\Approval\ApproverDirectory;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\DbDagStageWorkflowStarter;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\DbDagWorkflowRuntime;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\DbDagWorkflowSignals;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\WorkflowFieldPaths;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowEvents;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowTransitions;
use FlexCrm\Modules\Workflows\Application\Wakeups\Services\WorkflowWakeupAdmission;
use FlexCrm\Modules\Workflows\Application\Wakeups\Services\WorkflowWakeupHandler;
use FlexCrm\Modules\Workflows\Application\Wakeups\WorkflowWakeups;
use FlexCrm\Modules\Workflows\Contracts\SmartProcessVerticalRegistry;
use FlexCrm\Modules\Workflows\Contracts\FieldPathReader;
use FlexCrm\Modules\Workflows\Contracts\SafeExprEvaluator as SafeExprEvaluatorApi;
use FlexCrm\Modules\Workflows\Contracts\StageWorkflowStarter;
use FlexCrm\Modules\Workflows\Contracts\WorkflowRuntime;
use FlexCrm\Modules\Workflows\Contracts\WorkflowSignal;
use FlexCrm\Modules\Workflows\Domain\Expression\SafeExprEvaluator;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord;
use FlexCrm\Modules\Workflows\Domain\Template\DefaultVerticalRegistry;
use FlexCrm\Modules\Workflows\Infrastructure\ApproverResolution\AttendanceAbsenceLookup;
use FlexCrm\Modules\Workflows\Infrastructure\Outbox\OutboxWorkflowEvents;
use FlexCrm\Modules\Workflows\Infrastructure\Outbox\DeactivationWakeupPublisher;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Repositories\PgApproverDirectory;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Repositories\PgWorkflowRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Repositories\PgWorkflowWakeups;
use FlexCrm\Modules\Workflows\Infrastructure\StateMachine\WorkflowStateMachine;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutbox;
use FlexCrm\Modules\Tasks\Application\Wakeup\Services\WakeupDispatcher;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry as Wakeup;
use FlexCrm\Modules\Workflows\Infrastructure\Providers\WorkflowEndpointCatalog;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class WorkflowsServiceProvider extends ServiceProvider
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
            SafeExprEvaluatorApi::class => SafeExprEvaluator::class,
            WorkflowRuntime::class => DbDagWorkflowRuntime::class,
            WorkflowSignal::class => DbDagWorkflowSignals::class,
            StageWorkflowStarter::class => DbDagStageWorkflowStarter::class,
            FieldPathReader::class => WorkflowFieldPaths::class,
        ] as $port => $adapter) {
            $this->app->bind($port, $adapter);
        }
        $this->app->bindIf(SmartProcessVerticalRegistry::class, DefaultVerticalRegistry::class);
        foreach ([Wakeup::ApprovalSla, Wakeup::ApprovalEscalate, Wakeup::IncidentRetry, Wakeup::TimerFire, Wakeup::DeactivatedReroute, Wakeup::StepResume] as $type) {
            $key = WorkflowWakeupHandler::class.':'.$type->value;
            $this->app->bind($key, static fn ($app) => $app->makeWith(WorkflowWakeupHandler::class, ['registeredType' => $type]));
            $this->app->tag($key, 'crm.processes.wakeup_handlers');
        }
        $this->app->when(WakeupDispatcher::class)->needs('$handlers')->give(
            static fn ($app): iterable => $app->make(WorkflowWakeupAdmission::class)
                ->handlers($app->tagged('crm.tasks.wakeup_handlers'), $app->tagged('crm.processes.wakeup_handlers')),
        );
        $this->app->extend(OrgOutbox::class, static fn (OrgOutbox $outbox, $app): OrgOutbox =>
            new DeactivationWakeupPublisher($outbox, $app->make(ScopedDatabasePort::class), $app->make(WorkflowWakeups::class)));
    }
    public function boot(TenantSqlGuard $guard): void
    {
        foreach (WorkflowRecord::cases() as $record) {
            $guard->register('tenant', 'tasks', $record->value, 'company_id');
            $guard->register('tenant_queue', 'tasks', $record->value, 'company_id');
        }
        WorkflowEndpointCatalog::register($this->app->make(Router::class), $this->app);
    }
}
