<?php

declare(strict_types=1);

namespace App\Console;

use FlexChassis\Outbox\DirtySet\ReconciliationSweeper;
use FlexCrm\Modules\AgentRuntime\Application\Actions\ReconcileMeteredDispatchAction;
use FlexCrm\Modules\AgentRuntime\Application\Services\ConfirmationGate;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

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
            if ($container === null
                || !$container->bound(DatabaseManager::class)
                || !$container->bound(ConfirmationGate::class)) {
                return;
            }
            $db = $container->make(DatabaseManager::class)->connection();
            $expired = $db->select(
                "SELECT id, account_id, company_id FROM ai_agt.confirmation_gates
                 WHERE status = 'pending' AND ttl_expires_at <= clock_timestamp()
                 ORDER BY ttl_expires_at ASC LIMIT 100",
                [],
                false,
            );
            $gate = $container->make(ConfirmationGate::class);
            foreach ($expired as $row) {
                $gate->markExpired((string) $row->account_id, (string) $row->company_id, (string) $row->id);
            }
        })->name('ai:confirmations:expire')->everyMinute()->onOneServer()->withoutOverlapping(5);

        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(ReconcileMeteredDispatchAction::class)) {
                $_ = $container->make(ReconcileMeteredDispatchAction::class)->execute(hrtime(true) + 30_000_000_000);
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
