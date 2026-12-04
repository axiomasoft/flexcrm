<?php

declare(strict_types=1);

namespace App\Console;

use FlexChassis\Outbox\DirtySet\ReconciliationSweeper;
use FlexCrm\Modules\Notifications\Application\Services\RealtimeIntentWorker;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationProcessScope;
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

        $schedule->command('notifications:consume')
            ->name('notifications:consume')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->call(static function () use ($container): void {
            if ($container === null
                || !$container->bound(RealtimeIntentWorker::class)
                || !$container->bound(NotificationProcessScope::class)) {
                return;
            }
            $worker = $container->make(RealtimeIntentWorker::class);
            $scope = $container->make(NotificationProcessScope::class)->worker();
            $worker->expireLeases($scope);
            foreach ([false, true] as $notification) {
                for ($i = 0; $i < 100 && $worker->process($scope, $notification); $i++) {
                }
                for ($i = 0; $i < 25 && $worker->process($scope, $notification, reconcile: true); $i++) {
                }
            }
        })->name('messenger:intents:reconcile')->everyMinute()->onOneServer()->withoutOverlapping(5);

        $schedule->command('notifications:digest:flush')
            ->name('notifications:digest:flush')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(ReconciliationSweeper::class)) {
                $_ = $container->make(ReconciliationSweeper::class)->sweepOnce();
            }
        })->name('messenger:outbox:reconcile')->everyMinute()->onOneServer()->withoutOverlapping(5);
    }
}
