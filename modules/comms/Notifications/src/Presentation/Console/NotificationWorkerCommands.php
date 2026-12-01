<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Presentation\Console;

use FlexCrm\Modules\Notifications\Application\Services\DigestFlushWorker;
use FlexCrm\Modules\Notifications\Application\Services\RealtimeIntentWorker;
use FlexCrm\Modules\Notifications\Contracts\DigestMailer;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationProcessScope;
use FlexCrm\Modules\Notifications\Infrastructure\Outbox\NotificationOutboxWorker;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

final class NotificationWorkerCommands
{
    public static function register(): void
    {
        Artisan::command('notifications:consume', function (NotificationOutboxWorker $worker): void {
            $worker->handle((string) gethostname());
        });
        Artisan::command('comms:intents:reconcile', function (RealtimeIntentWorker $worker, NotificationProcessScope $scopes): void {
            self::relay($worker, $scopes);
        });
        Artisan::command('notifications:digest:flush', function (DigestFlushWorker $worker, NotificationProcessScope $scopes): void {
            $scope = $scopes->worker();
            for ($i = 0; $i < 50 && $worker->handle($scope) > 0; $i++) {
            }
        });
    }

    public static function schedule(Schedule $schedule): void
    {
        if (getenv('FLEXCRM_NOTIFICATIONS_PROCESS') !== 'worker') {
            return;
        }
        if (getenv('FLEXCRM_FEED_PROCESS') !== 'worker') {
            $schedule->command('social:events:consume')->everySecond();
        }
        $schedule->command('notifications:consume')->everySecond();
        $schedule->call(static fn () => self::relay(app(RealtimeIntentWorker::class), app(NotificationProcessScope::class)))
            ->name('comms:intents:reconcile')->everySecond();
        if (app()->bound(DigestMailer::class)) {
            $schedule->command('notifications:digest:flush')->everyMinute();
        }
    }

    private static function relay(RealtimeIntentWorker $worker, NotificationProcessScope $scopes): void
    {
        $scope = $scopes->worker();
        $worker->expireLeases($scope);
        foreach ([false, true] as $notification) {
            for ($i = 0; $i < 100 && $worker->process($scope, $notification); $i++) {
            }
            for ($i = 0; $i < 25 && $worker->process($scope, $notification, reconcile: true); $i++) {
            }
        }
    }
}
