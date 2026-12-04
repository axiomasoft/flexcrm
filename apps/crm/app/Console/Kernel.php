<?php

declare(strict_types=1);

namespace App\Console;

use FlexChassis\Outbox\DirtySet\ReconciliationSweeper;
use FlexChassis\Outbox\Schema\PartitionMaintainer;
use FlexCrm\Modules\Tasks\Application\Wakeup\Services\WakeupDispatcher;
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
            if ($container !== null && $container->bound(WakeupDispatcher::class)) {
                $container->make(WakeupDispatcher::class);
            }
        })->name('crm:tasks:wakeups-dispatch')->everyMinute()->onOneServer()->withoutOverlapping(5);

        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(PartitionMaintainer::class)) {
                $container->make(PartitionMaintainer::class);
            }
        })->name('crm:partitions:ensure')->daily()->onOneServer()->withoutOverlapping(60);

        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(ReconciliationSweeper::class)) {
                $_ = $container->make(ReconciliationSweeper::class)->sweepOnce();
            }
        })->name('crm:outbox:reconcile')->everyMinute()->onOneServer()->withoutOverlapping(5);
    }
}
