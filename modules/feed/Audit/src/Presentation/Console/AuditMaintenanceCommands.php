<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Console;

use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Schedule;

final class AuditMaintenanceCommands
{
    public static function register(): void
    {
        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                EnsureAuditPartitionsCommand::class,
                SealAuditMerkleCommand::class,
                VerifyAuditMerkleCommand::class,
                ArchiveAuditPartitionsCommand::class,
                ConsumeAuditOutboxCommand::class,
                ObserveAuditTransportCommand::class,
            ]);
        });
    }

    public static function schedule(Schedule $schedule): void
    {
        $process = getenv('AUDIT_PROCESS');
        if ($process === 'maintenance') {
            $schedule->command('audit:partitions:ensure')->daily();
            $schedule->command('audit:merkle:seal')->everyMinute();
            $schedule->command('audit:partitions:archive-expired')->hourly();
        } elseif ($process === 'worker') {
            $schedule->command('audit:outbox:consume')->everyTenSeconds();
            $schedule->command('audit:transport:observe')->everyTenSeconds()->withoutOverlapping(1);
        }
    }
}
