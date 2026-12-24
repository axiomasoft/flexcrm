<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Providers;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Client\{CurlWireTransport, WireClient};
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutbox;
use FlexCrm\Modules\Tasks\Application\Wakeup\Services\WakeupDispatcher;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry as Wakeup;
use FlexCrm\Modules\Workflows\Application\Approval\{AbsenceLookup, ApproverDirectory};
use FlexCrm\Modules\Workflows\Application\Runtime\Services\{DbDagStageWorkflowStarter, DbDagWorkflowRuntime, DbDagWorkflowSignals, WorkflowFieldPaths};
use FlexCrm\Modules\Workflows\Application\Runtime\{WorkflowEvents, WorkflowRepository, WorkflowTransitions};
use FlexCrm\Modules\Workflows\Application\Wakeups\Services\{WorkflowWakeupAdmission, WorkflowWakeupHandler};
use FlexCrm\Modules\Workflows\Application\Wakeups\WorkflowWakeups;
use FlexCrm\Modules\Workflows\Contracts\{FieldPathReader, SafeExprEvaluator as SafeExprEvaluatorApi, SmartProcessVerticalRegistry, StageWorkflowStarter, WorkflowRuntime, WorkflowSignal};
use FlexCrm\Modules\Workflows\Domain\Expression\SafeExprEvaluator;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord;
use FlexCrm\Modules\Workflows\Domain\Template\DefaultVerticalRegistry;
use FlexCrm\Modules\Workflows\Infrastructure\ApproverResolution\AttendanceAbsenceLookup;
use FlexCrm\Modules\Workflows\Application\Actions\ReceiveSimulatedSigningReceiptAction;
use FlexCrm\Modules\Workflows\Infrastructure\Consumers\SigningEvidenceConsumer;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\ReconcileSigningAttemptRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Outbox\{DeactivationWakeupPublisher, OutboxWorkflowEvents};
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Repositories\{PgApproverDirectory, PgWorkflowRepository, PgWorkflowWakeups};
use FlexCrm\Modules\Workflows\Infrastructure\StateMachine\WorkflowStateMachine;
use FlexCrm\Modules\Workflows\Infrastructure\Wire\{FilesSigningEvidenceClient, SigningWireAdmission};
use Illuminate\Database\DatabaseManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class WorkflowsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->bindPorts();
        $this->app->bindIf(SmartProcessVerticalRegistry::class, DefaultVerticalRegistry::class);
        $this->app->when([SigningWireAdmission::class, FilesSigningEvidenceClient::class])
            ->needs(WireClient::class)->give(self::buildWireClient(...));
        $this->app->singleton(SigningEvidenceConsumer::class);
        $this->app->singleton(ReconcileSigningAttemptRepository::class);
        $this->app->singleton(ReceiveSimulatedSigningReceiptAction::class);
        $this->registerWakeupHandlers();
        $this->app->extend(OrgOutbox::class, static fn (OrgOutbox $outbox, $app): OrgOutbox =>
            new DeactivationWakeupPublisher($outbox, $app->make(ScopedDatabasePort::class), $app->make(WorkflowWakeups::class)));
    }

    private function bindPorts(): void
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
    }

    private static function buildWireClient($app): WireClient
    {
        $origin = getenv('FLEXCRM_FILES_WIRE_ORIGIN') ?: $app['config']->get('verticals.files_wire_origin', '');

        return new WireClient($app->make(WireProtocol::class), new CurlWireTransport(self::filesOrigins($origin), curl_init(...), curl_exec(...)),
            $app->make(DatabaseManager::class)->getConnections(...));
    }

    /** @return array<string, string> */
    private static function filesOrigins(mixed $origin): array
    {
        return is_string($origin) && str_starts_with($origin, 'https://') ? ['files' => $origin] : [];
    }

    private function registerWakeupHandlers(): void
    {
        foreach ([Wakeup::ApprovalSla, Wakeup::ApprovalEscalate, Wakeup::IncidentRetry, Wakeup::TimerFire, Wakeup::DeactivatedReroute, Wakeup::StepResume] as $type) {
            $key = WorkflowWakeupHandler::class.':'.$type->value;
            $this->app->bind($key, static fn ($app) => $app->makeWith(WorkflowWakeupHandler::class, ['registeredType' => $type]));
            $this->app->tag($key, 'crm.processes.wakeup_handlers');
        }
        $this->app->when(WakeupDispatcher::class)->needs('$handlers')->give(
            static fn ($app): iterable => $app->make(WorkflowWakeupAdmission::class)
                ->handlers($app->tagged('crm.tasks.wakeup_handlers'), $app->tagged('crm.processes.wakeup_handlers')),
        );
    }
    public function boot(TenantSqlGuard $guard): void
    {
        foreach (WorkflowRecord::cases() as $record) {
            $guard->register('tenant', 'tasks', $record->value, 'company_id');
            $guard->register('tenant_queue', 'tasks', $record->value, 'company_id');
        }
        foreach (['signing_profiles', 'signing_envelopes', 'signing_parties', 'signing_attempts', 'personnel_batches', 'personnel_cases'] as $table) { $guard->register('tenant', 'workflows', $table, 'company_id'); }
        WorkflowEndpointCatalog::register($this->app->make(Router::class), $this->app);
    }
}
