<?php

declare(strict_types=1);

namespace App\Console;

use App\Console\Commands\ConsumeFilesOwnerOperations;
use FlexCrm\Modules\DocumentVault\Infrastructure\Consumers\InitialFilesDirectoryConsumer;
use Illuminate\Console\Application as Artisan;
use FlexChassis\Outbox\DirtySet\ReconciliationSweeper;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

final class Kernel extends ConsoleKernel
{
    public const string LOCK_STORE = 'central';

    public static function registerOwnerCommand(): void
    {
        require_once __DIR__.'/Commands/ConsumeFilesOwnerOperations.php';
        Artisan::starting(static fn (Artisan $artisan) => $artisan->resolve(ConsumeFilesOwnerOperations::class));
    }

    protected function schedule(Schedule $schedule): void
    {
        self::registerSchedule($schedule, $this->app);
    }

    public static function registerInitialDirectorySchedule(Schedule $schedule, ?Container $container = null): void
    {
        foreach ($schedule->events() as $event) {
            if ($event->description === 'files:initial-directory:consume') {
                return;
            }
        }
        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(InitialFilesDirectoryConsumer::class)) {
                $_ = $container->make(InitialFilesDirectoryConsumer::class)->run();
            }
        })->name('files:initial-directory:consume')->everyMinute()->onOneServer()->withoutOverlapping(5);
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

        self::registerInitialDirectorySchedule($schedule, $container);
        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(ReconciliationSweeper::class)) {
                $_ = $container->make(ReconciliationSweeper::class)->sweepOnce();
            }
        })->name('files:outbox:reconcile')->everyMinute()->onOneServer()->withoutOverlapping(5);
    }
}
