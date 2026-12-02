<?php

declare(strict_types=1);

namespace FlexChassis\Runtime;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class RuntimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $enforcePinnedFlags = static function (): void {
            config()->set('cache.serializable_classes', false);
            $pinnedFalse = config('runtime.pinned_config_false', []);
            if (is_array($pinnedFalse)) {
                foreach ($pinnedFalse as $key) {
                    if (is_string($key) && $key !== '') {
                        config()->set($key, false);
                    }
                }
            }
        };
        $enforcePinnedFlags();
        $this->app->booting($enforcePinnedFlags);

        $this->app->singleton(ConnectionHygiene::class);
        $this->app->singleton(StateMachineSqlGuard::class);
        $this->app->singleton(TenantSqlGuard::class);
        $this->app->singleton(SqlGuardChain::class);
        $this->app->singleton(ProgressHeartbeat::class, static fn (Application $app) =>
            new ProgressHeartbeat($app->storagePath('runtime-progress')));
        $this->app->singleton(FileSecrets::class, static function (): FileSecrets {
            $dir = config('runtime.secrets_dir');
            if (is_string($dir) && $dir !== '') {
                return new FileSecrets($dir);
            }
            $serviceId = config('runtime.service_id');
            if (!is_string($serviceId) || $serviceId === '') {
                throw new RuntimeException('Missing runtime.service_id for FileSecrets mount.');
            }
            return new FileSecrets('/run/secrets/'.$serviceId);
        });
        $this->app->singleton(QueueRegistry::class, static fn (Application $app) =>
            new QueueRegistry($app->make(FileSecrets::class), $app->make(ConnectionHygiene::class)));
    }

    public function boot(TenantQueueRegistrar $queues, SqlGuardChain $sql, Dispatcher $events, DatabaseManager $db): void
    {
        $queues->register();
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            $prefix = $this->app->bound('config')
                ? $this->app->make('config')->get('runtime.problem_type_prefix', 'urn:app:error:')
                : 'urn:app:error:';
            ContextRequestBoundaryMiddleware::registerExceptionRenderer(
                $handler,
                is_string($prefix) && $prefix !== '' ? $prefix : 'urn:app:error:',
            );
        });
        $events->listen(ConnectionEstablished::class, static fn (ConnectionEstablished $e) => $sql->attach($e->connection));
        foreach ($db->getConnections() as $connection) {
            $sql->attach($connection);
        }
        $markScheduler = static function (): void {
            try {
                app(ConnectionHygiene::class)->assertIdle();
                app(ProgressHeartbeat::class)->mark('scheduler');
            } catch (RuntimePoisonedException $failure) {
                self::abortPoisoned($failure);
            }
        };
        $events->listen(ScheduledTaskFinished::class, $markScheduler);
        $events->listen(CommandStarting::class, static function (CommandStarting $event) use ($markScheduler): void {
            if ($event->command === 'schedule:run') {
                $markScheduler();
            }
        });
    }

    public static function abortPoisoned(RuntimePoisonedException $failure): never
    {
        error_log($failure->getMessage());
        exit(ConnectionHygiene::POISON_EXIT);
    }
}
