<?php

declare(strict_types=1);

namespace FlexCrm\Box\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

final class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule): void
    {
        Schedule::alwaysOnOneServer();

        $schedule->command('tasks:wakeups:dispatch')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->command('crm:partitions:ensure')
            ->daily()
            ->onOneServer()
            ->withoutOverlapping(30);

        $schedule->command('outbox:reconcile')
            ->everyFiveMinutes()
            ->onOneServer()
            ->withoutOverlapping(5);
    }
}
