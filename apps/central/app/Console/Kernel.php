<?php

declare(strict_types=1);

namespace App\Console;

use FlexChassis\Outbox\DirtySet\ReconciliationSweeper;
use FlexCrm\Modules\Entitlements\Infrastructure\Jobs\EnforceOverQuotaGraceJob;
use FlexCrm\Modules\Entitlements\Infrastructure\Jobs\SweepExpiredSeatLeasesJob;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\PolicyEpochPublisher;
use FlexCrm\Modules\Provisioning\Application\SagaWatchdogService;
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
            if ($container !== null && $container->bound(SagaWatchdogService::class)) {
                $container->make(SagaWatchdogService::class)->tick();
            }
        })->name('cp:provisioning:watchdog')->everyMinute()->onOneServer()->withoutOverlapping(5);

        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(PolicyEpochPublisher::class)) {
                $container->make(PolicyEpochPublisher::class)->drainPending();
            }
        })->name('cp:entitlements:publish-pending')->everyMinute()->onOneServer()->withoutOverlapping(2);

        $schedule->job(new EnforceOverQuotaGraceJob())
            ->name('cp:entitlements:enforce-over-quota-grace')
            ->everyFifteenMinutes()
            ->onOneServer()
            ->withoutOverlapping(15);

        $schedule->job(new SweepExpiredSeatLeasesJob())
            ->name('cp:entitlements:sweep-expired-seat-leases')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->command('cp:fleet:tick')
            ->name('cp:fleet:tick')
            ->everyFiveMinutes()
            ->onOneServer()
            ->withoutOverlapping(15);

        $schedule->command('identity:deliver-password-resets')
            ->name('identity:deliver-password-resets')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->command('ai-metering:sweep-reservations')
            ->name('ai-metering:sweep-reservations')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(ReconciliationSweeper::class)) {
                $_ = $container->make(ReconciliationSweeper::class)->sweepOnce();
            }
        })->name('central:outbox:reconcile')->everyMinute()->onOneServer()->withoutOverlapping(5);
    }
}
