<?php

declare(strict_types=1);

namespace App\Operations;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Outbox\Contracts\DirtySetSignalInterface;
use FlexChassis\Outbox\DirtySet\PhpRedisDirtySetClient;
use FlexChassis\Outbox\DirtySet\RedisDirtySetCoordinator;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\PipelineHooks;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TenantDynamicConnectionResolver;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskAction;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Psr\Log\LoggerInterface;

final class OperationServiceProvider extends ServiceProvider
{
    /** @var array<string, class-string<OperationResource>> */
    private const array REST_OPERATIONS = ['tasks.tasks.create' => CreateTaskResource::class];

    public static function resourceClass(string $id): string
    {
        return self::REST_OPERATIONS[$id] ?? throw new LogicException('Unsupported CRM operation binding.');
    }

    public function register(): void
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
        $this->app->scoped(CrmOperationHost::class);
        $this->app->scoped(PipelineHooks::class, static fn (Application $app): PipelineHooks => $app->make(CrmOperationHost::class)->hooks());
        $this->app->scoped(OperationPipeline::class, static fn (Application $app): OperationPipeline => new OperationPipeline(
            $app->make(PipelineHooks::class), static fn () => $app->make(TenantDynamicConnectionResolver::class)->connection(),
            logger: $app->make(LoggerInterface::class), withinTenantScope: $app->make(TenantSqlGuard::class)->within(...),
        ));
        $this->app->singletonIf(DirtySetSignalInterface::class, static function (Application $app): DirtySetSignalInterface {
            $redis = $app->make('config')->get('database.redis.default');
            return new RedisDirtySetCoordinator(new PhpRedisDirtySetClient($redis['host'], (int) $redis['port'], $redis['password'] ?? null, (int) $redis['database']));
        });
        $this->app->singleton(TaskCreationEvents::class, static function (Application $app): TaskCreationEvents {
            $consumers = [];
            foreach ($app->make('crm.operations.manifest')['modules'] as $module) {
                foreach ($module['event_consumers'] as $subscription) {
                    $consumers[$subscription['eventType']][] = $subscription['consumerName'];
                }
            }
            return new TaskCreationEvents($app->make(ScopedDatabasePort::class), $consumers);
        });
        $this->app->bind(CreateTaskAction::class, static fn (Application $app): CreateTaskAction => new CreateTaskAction(
            $app->make(TaskRepository::class), $app->make(TaskCreationEvents::class)->publish(...),
        ));
    }

    public function boot(Router $router): void
    {
        if (!$this->app->routesAreCached() && is_file($this->app->bootstrapPath('cache/flex_manifest.php'))) {
            foreach (array_keys(self::REST_OPERATIONS) as $id) {
                $spec = $this->app->make($id);
                $router->match([$spec->rest['method']], $spec->rest['path'], RestOperationController::class)
                    ->middleware('api')->name($spec->operationId);
            }
        }
    }
}
