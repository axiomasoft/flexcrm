<?php

declare(strict_types=1);

namespace App\Operations;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Outbox\Contracts\DirtySetSignalInterface;
use FlexChassis\Outbox\DirtySet\PhpRedisDirtySetClient;
use FlexChassis\Outbox\DirtySet\RedisDirtySetCoordinator;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityRelationRepository;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Outbox\EntityLifecycleOutboxPublisher;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Persistence\PgEntityRelationRepository;
use FlexCrm\Modules\Workflows\Application\Actions\DispatchAutomationEventAction;
use FlexCrm\Modules\Workflows\Application\Services\AutomationAntiLoopService;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\RedisEntitySlidingWindow;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\TarifflerQuotaPacer;
use FlexCrm\Modules\Workflows\Infrastructure\Outbox\EntityUpdateConsumer;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg\PgAutomationRuleRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg\PgAutomationRunRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\ServiceProvider;

final class EntityDeliveryServiceProvider extends ServiceProvider
{
    public function register(): void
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
