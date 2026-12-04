<?php

declare(strict_types=1);

namespace App\Console;

use FlexChassis\Outbox\DirtySet\ReconciliationSweeper;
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

        $schedule->command('files:pitr-purge')
            ->name('files:pitr-purge')
            ->everyFiveMinutes()
            ->onOneServer()
            ->withoutOverlapping(15);

        $schedule->command('files:collaboration:reconcile-control')
            ->name('files:collaboration:reconcile-control')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->command('files:sheets:reconcile-tariff')
            ->name('files:sheets:reconcile-tariff')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(ReconciliationSweeper::class)) {
                $_ = $container->make(ReconciliationSweeper::class)->sweepOnce();
            }
        })->name('files:outbox:reconcile')->everyMinute()->onOneServer()->withoutOverlapping(5);
    }
}
