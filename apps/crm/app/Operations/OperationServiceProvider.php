<?php

declare(strict_types=1);

namespace App\Operations;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Outbox\Contracts\DirtySetSignalInterface;
use FlexChassis\Outbox\DirtySet\PhpRedisDirtySetClient;
use FlexChassis\Outbox\DirtySet\RedisDirtySetCoordinator;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\PipelineHooks;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TenantDynamicConnectionResolver;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityRelationRepository;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Outbox\EntityLifecycleOutboxPublisher;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Persistence\PgEntityRelationRepository;
use FlexCrm\Modules\Organization\Contracts\DepartmentImpact;
use FlexCrm\Modules\Organization\Infrastructure\Queue\RemoveCompanyMemberWorker;
use FlexCrm\Modules\Commerce\Application\Actions\ReconcileStockOrderAction;
use FlexCrm\Modules\Commerce\Application\Services\OrderReturnCoordinator;
use FlexCrm\Modules\Commerce\Infrastructure\Providers\StockOperationServiceProvider;
use FlexCrm\Modules\Commerce\Infrastructure\Queue\CheckoutOrderWorker;
use FlexCrm\Modules\Commerce\Infrastructure\Queue\OrderPaymentWorker;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\CheckoutTenantCartRepository;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ReconcileStockOrderRepository;
use FlexCrm\Modules\Sales\Application\Actions\ReceiveSiteRequestAction;
use FlexCrm\Modules\Sales\Contracts\ReceiveSiteRequest;
use FlexCrm\Modules\Sales\Infrastructure\Marketing\CampaignDeliveryWorker;
use FlexCrm\Modules\Sales\Infrastructure\Repositories\ReceiveSiteRequestRepository;
use FlexCrm\Modules\Sites\Application\Actions\BindStoreToReleaseAction;
use FlexCrm\Modules\Sites\Infrastructure\Queue\DeliverSiteSubmissionWorker;
use FlexCrm\Modules\Sites\Infrastructure\Queue\SiteReleaseWorker;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\AcceptFormSubmissionRepository;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\TransitionTaskStatusAction;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskStatusEvents;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskStatusTransitionAdmission;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Workflows\Application\Actions\DispatchAutomationEventAction;
use FlexCrm\Modules\Workflows\Application\Services\AutomationAntiLoopService;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\RedisEntitySlidingWindow;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\TarifflerQuotaPacer;
use FlexCrm\Modules\Workflows\Infrastructure\Outbox\EntityUpdateConsumer;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg\PgAutomationRuleRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg\PgAutomationRunRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Queue\PreparePersonnelCaseWorker;
use FlexCrm\Modules\Workflows\Infrastructure\Queue\SigningAttemptWorker;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\ReconcileSigningAttemptRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Psr\Log\LoggerInterface;

final class OperationServiceProvider extends ServiceProvider
{
    /** @var array<string, class-string<OperationResource>> */
    private const array REST_OPERATIONS = [
        'tasks.tasks.create' => CreateTaskResource::class,
        'tasks.tasks.transition_status' => TransitionTaskResource::class,
    ];

    public static function resourceClass(string $id): string
    {
        return self::REST_OPERATIONS[$id] ?? throw new LogicException('Unsupported CRM operation binding.');
    }

    public function register(): void
    {
        $this->app->register(StockOperationServiceProvider::class);
        $this->commands([ConsumeEntityUpdatesCommand::class]);
        $this->registerOperationSpecs();
        $this->app->scoped(DepartmentImpact::class, DepartmentImpactProjection::class);
        $this->app->scoped(AuthorizedProjectRead::class);
        $this->app->scoped(CrmOperationIntentRepository::class, static fn (Application $app) =>
            new CrmOperationIntentRepository($app->make(ScopedDatabasePort::class), $app->make(JcsCanonicalizer::class),
                getenv('FLEXCRM_OPERATION_ENQUEUE') !== '0'));
        $this->app->scoped(RemoveCompanyMemberWorker::class);
        $this->app->scoped(ReconcileStockOrderRepository::class);
        $this->app->scoped(ReconcileStockOrderAction::class);
        $this->app->scoped(OrderReturnCoordinator::class);
        $this->app->scoped(CheckoutTenantCartRepository::class);
        $this->app->scoped(CheckoutOrderWorker::class);
        $this->app->scoped(OrderPaymentWorker::class);
        $this->app->scoped(BindStoreToReleaseAction::class);
        $this->app->scoped(SiteReleaseWorker::class);
        $this->app->scoped(ReceiveSiteRequestRepository::class);
        $this->app->scoped(ReceiveSiteRequestAction::class);
        $this->app->alias(ReceiveSiteRequestAction::class, ReceiveSiteRequest::class);
        $this->app->scoped(AcceptFormSubmissionRepository::class);
        $this->app->scoped(DeliverSiteSubmissionWorker::class);
        $this->app->scoped(PreparePersonnelCaseWorker::class);
        $this->app->scoped(SigningAttemptWorker::class);
        $this->app->scoped(ReconcileSigningAttemptRepository::class);
        $this->app->tag([RemoveCompanyMemberWorker::class, ReconcileStockOrderAction::class, CampaignDeliveryWorker::class, OrderPaymentWorker::class, PreparePersonnelCaseWorker::class, SigningAttemptWorker::class], CrmOperationIntentHandler::class);
        $this->app->scoped(CrmOperationIntentDispatcher::class);
        $this->app->when(CrmOperationIntentDispatcher::class)->needs('$handlers')->giveTagged(CrmOperationIntentHandler::class);
        $this->app->when(CrmOperationIntentDispatcher::class)->needs('$trustedKeys')
            ->give(static fn (Application $app) => $app->make('config')->get('database.tenant_route_keys', []));
        $this->app->scoped(CrmOperationHost::class);
        $this->app->scoped(PipelineHooks::class, static fn (Application $app): PipelineHooks => $app->make(CrmOperationHost::class)->hooks());
        $this->app->scoped(OperationPipeline::class, static fn (Application $app): OperationPipeline => new OperationPipeline(
            $app->make(PipelineHooks::class), static fn () => $app->make(TenantDynamicConnectionResolver::class)->connection(),
            logger: $app->make(LoggerInterface::class), withinTenantScope: $app->make(TenantSqlGuard::class)->within(...),
        ));
        $this->registerEntityDelivery();
        $this->app->scoped(TaskCreationEvents::class);
        $this->app->alias(TaskCreationEvents::class, TaskStatusEvents::class);
        $this->app->alias(TransitionTaskResource::class, TaskStatusTransitionAdmission::class);
        $this->app->scoped(TransitionTaskStatusAction::class);
        $this->app->bind(CreateTaskAction::class, static fn (Application $app): CreateTaskAction => new CreateTaskAction(
            $app->make(TaskRepository::class), $app->make(TaskCreationEvents::class)->publish(...),
        ));
    }

    public function boot(Router $router): void
    {
        if (!$this->app->routesAreCached() && is_file($this->app->bootstrapPath('cache/flex_manifest.php'))) {
            $this->registerManifestRoutes($router);
        }
    }

    private function registerOperationSpecs(): void
    {
        $this->app->singleton('crm.operations.manifest', static function (Application $app): array {
            $path = $app->bootstrapPath('cache/flex_manifest.php');
            if (!is_file($path)) {
                throw new LogicException('Build the CRM SDK manifest with tools/bin/manifest-compile --cell=crm.');
            }
            return require $path;
        });
        foreach (self::REST_OPERATIONS as $id => $resource) {
            $this->app->singleton($id, static fn (Application $app): CompiledOperationSpec =>
                CompiledOperationSpec::fromManifest($app->make('crm.operations.manifest')['operations'][$id]));
            $this->app->scoped($resource);
        }
    }

    private function registerManifestRoutes(Router $router): void
    {
        foreach (array_keys(self::REST_OPERATIONS) as $id) {
            $spec = $this->app->make($id);
            $router->match([$spec->rest['method']], $spec->rest['path'], RestOperationController::class)
                ->middleware('api')->name($spec->operationId);
        }
    }

    private function registerEntityDelivery(): void
    {
        $this->app->singletonIf(DirtySetSignalInterface::class, static function (Application $app): DirtySetSignalInterface {
            $redis = $app->make('config')->get('database.redis.default');
            return new RedisDirtySetCoordinator(new PhpRedisDirtySetClient($redis['host'], (int) $redis['port'], $redis['password'] ?? null, (int) $redis['database']));
        });
        $this->app->singleton(CrmEventSubscriptions::class, static fn (Application $app): CrmEventSubscriptions =>
            new CrmEventSubscriptions($app->make('crm.operations.manifest')['modules']));
        $this->app->bind(EntityUpdateConsumer::NAME, static function (Application $app): EntityUpdateConsumer {
            $entry = $app->make(CrmEventSubscriptions::class)->registration(EntityUpdateConsumer::EVENT, EntityUpdateConsumer::NAME);
            $scoped = $app->make(ScopedDatabasePort::class);
            [$worker, $tenant] = $scoped->run(static fn (): array => [$scoped->connection(), $scoped->scope()]);
            $limits = [
                'slidingWindow' => $app->make(RedisEntitySlidingWindow::class),
                'quotaPacer' => $app->make(TarifflerQuotaPacer::class),
            ];
            $resolve = static function (Connection $db, Closure $within) use ($app, $entry, $limits): DispatchAutomationEventAction {
                $repos = ['rules' => new PgAutomationRuleRepository($db, $within), 'runs' => new PgAutomationRunRepository($db, $within, $app->make(StateMachineSqlGuard::class))];
                return $app->makeWith($entry['handlerClass'], $repos + [
                    'antiLoop' => $app->makeWith(AutomationAntiLoopService::class, $repos + $limits),
                    'requireConfiguredEffects' => true,
                ]);
            };
            return new EntityUpdateConsumer($worker, $tenant, $app->make(TenantSqlGuard::class), $resolve, $entry['maxBatchSize']);
        });
        $this->app->scoped(EntityLifecycleOutboxPublisher::class, static fn (Application $app): EntityLifecycleOutboxPublisher =>
            new EntityLifecycleOutboxPublisher($app->make(ScopedDatabasePort::class)->connection(...),
                publishToSubscribers: $app->make(CrmEventSubscriptions::class)->write(...)));
        $this->app->scoped(EntityRelationRepository::class, static fn (Application $app): EntityRelationRepository =>
            new PgEntityRelationRepository($app->make(ScopedDatabasePort::class)->connection(...), $app->make(EntityLifecycleOutboxPublisher::class)));
    }
}
