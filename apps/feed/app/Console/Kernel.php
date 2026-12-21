<?php

declare(strict_types=1);

namespace App\Console;

use FlexChassis\Outbox\DirtySet\ReconciliationSweeper;
use FlexCrm\Modules\Feed\Infrastructure\Outbox\FeedWorker;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use WeakMap;

final class Kernel extends ConsoleKernel
{
    public const string LOCK_STORE = 'central';

    /** @var WeakMap<Schedule, bool>|null */
    private static ?WeakMap $registeredSchedules = null;

    protected function schedule(Schedule $schedule): void
    {
        self::registerSchedule($schedule, $this->app);
    }

    public static function registerSchedule(Schedule $schedule, ?Container $container = null): void
    {
        self::$registeredSchedules ??= new WeakMap();
        if (isset(self::$registeredSchedules[$schedule])) {
            return;
        }
        self::$registeredSchedules[$schedule] = true;
        if (method_exists(Schedule::class, 'alwaysOnOneServer')) {
            Schedule::alwaysOnOneServer();
        }
        $schedule->useCache(self::LOCK_STORE);

        $schedule->command('audit:partitions:ensure')
            ->name('audit:partitions:ensure')
            ->daily()
            ->onOneServer()
            ->withoutOverlapping(60);

        $schedule->command('audit:merkle:seal')
            ->name('audit:merkle:seal')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->command('audit:partitions:archive-expired')
            ->name('audit:partitions:archive-expired')
            ->hourly()
            ->onOneServer()
            ->withoutOverlapping(60);

        $schedule->command('audit:outbox:consume')
            ->name('audit:outbox:consume')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->command('audit:erasure:receipts')
            ->name('audit:erasure:receipts')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->command('audit:erasure:advance')
            ->name('audit:erasure:advance')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->command('audit:webhooks:consume')
            ->name('audit:webhooks:consume')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->command('audit:webhooks:schedule')
            ->name('audit:webhooks:schedule')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(FeedWorker::class)) {
                $_ = $container->make(FeedWorker::class)->consume((string) gethostname());
            }
        })->name('feed:events:consume')->everyMinute()->onOneServer()->withoutOverlapping(5);

        $schedule->command('feed:sck-outbox:relay')
            ->name('feed:sck-outbox:relay')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->command('feed:posts:publish-pending')
            ->name('feed:posts:publish-pending')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(ReconciliationSweeper::class)) {
                $_ = $container->make(ReconciliationSweeper::class)->sweepOnce();
            }
        })->name('feed:outbox:reconcile')->everyMinute()->onOneServer()->withoutOverlapping(5);
    }
}
