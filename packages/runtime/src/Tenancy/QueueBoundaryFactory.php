<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tenancy;

use Closure;
use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\RuntimeServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduleInterruptCommand;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Providers\ArtisanServiceProvider;
use Illuminate\Queue\Console\RestartCommand;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Worker;
use LogicException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Throwable;

final readonly class QueueBoundaryFactory
{
    /** @param Closure(): string $activeGeneration */
    public function __construct(
        private QueueRegistry $registry,
        private TenantRuntime $runtime,
        private Closure $activeGeneration,
    ) {}

    /** Keep worker control keys out of the default tenant cache. */
    public static function registerControlCommands(Application $app): void
    {
        $app->register(ArtisanServiceProvider::class);
        $central = static fn (Application $app): Repository => $app->make(CacheFactory::class)->store('central');
        $app->when(ScheduleInterruptCommand::class)->needs(Repository::class)->give($central);
        $app->afterResolving(Schedule::class, static fn (Schedule $schedule) => $schedule->useCache('central'));
        $app->singleton(RestartCommand::class, static fn (Application $app) => new RestartCommand($central($app)));
        $app->singleton(WorkCommand::class, static function (Application $app) use ($central): WorkCommand {
            $worker = $app->make('queue.worker');
            if (!$worker instanceof Worker) {
                throw new LogicException('Expected a Laravel queue worker.');
            }

            return new WorkCommand($worker, $central($app));
        });
    }

    /**
     * The registry calls this only after the worker boundary resets connections and verifies the envelope.
     *
     * @param Closure(array<string, bool|int|string|null>): Selection $select
     * @param Closure(array<string, bool|int|string|null>): mixed $handle
     */
    public function register(string $type, Closure $select, Closure $handle): void
    {
        $this->registry->register($type, function (array $payload) use ($select, $handle): mixed {
            try {
                $selection = $select($payload);
                if (!TenantSelectionMode::isTenant($selection)) {
                    throw new ContextDenied();
                }

                return $this->runtime->run($selection, new Purpose('tenant:queue'), function () use ($payload, $handle): mixed {
                    RecoveryGenerationFence::assertMatches(($this->activeGeneration)(), $payload['recovery_generation'] ?? null);

                    return $handle($payload);
                });
            } catch (Throwable $failure) {
                try {
                    $this->runtime->current();
                } catch (RuntimePoisoned $poison) {
                    RuntimeServiceProvider::abortPoisoned(
                        new RuntimePoisonedException('Tenant worker failed to restore its frame.', ConnectionHygiene::POISON_EXIT, $poison),
                    );
                }

                throw $failure;
            }
        });
    }
}
