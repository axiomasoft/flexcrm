<?php

declare(strict_types=1);

namespace App\Console;

use FlexChassis\Outbox\DirtySet\ReconciliationSweeper;
use FlexCrm\Modules\AgentRuntime\Application\Ports\ConfirmationStore;
use FlexCrm\Modules\AgentRuntime\Application\Ports\RunStateStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;

final class Kernel extends ConsoleKernel
{
    public const string LOCK_STORE = 'central';

    protected function schedule(Schedule $schedule): void
    {
        self::registerSchedule($schedule, $this->app);
    }

    public static function registerSchedule(Schedule $schedule, ?Container $container = null): void
    {
        if (method_exists(Schedule::class, 'alwaysOnOneServer')) {
            Schedule::alwaysOnOneServer();
        }
        $schedule->useCache(self::LOCK_STORE);

        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(ConfirmationStore::class)) {
                $container->make(ConfirmationStore::class);
            }
        })->name('ai:confirmations:expire')->everyMinute()->onOneServer()->withoutOverlapping(5);

        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(RunStateStore::class)) {
                $container->make(RunStateStore::class);
            }
        })->name('ai:dispatch-guards:reconcile')->everyMinute()->onOneServer()->withoutOverlapping(5);

        $schedule->command('knowkit:pgvector:verify-hnsw')
            ->name('ai:knowkit:verify-hnsw')
            ->hourly()
            ->onOneServer()
            ->withoutOverlapping(30);

        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(ReconciliationSweeper::class)) {
                $_ = $container->make(ReconciliationSweeper::class)->sweepOnce();
            }
        })->name('ai:outbox:reconcile')->everyMinute()->onOneServer()->withoutOverlapping(5);
    }
}
