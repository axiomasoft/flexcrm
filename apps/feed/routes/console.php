<?php

declare(strict_types=1);

use FlexCrm\Modules\Audit\Presentation\Console\AuditMaintenanceCommands;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

AuditMaintenanceCommands::register();
app()->afterResolving(Schedule::class, AuditMaintenanceCommands::schedule(...));

app()->afterResolving(Schedule::class, static function (Schedule $schedule): void {
    if (getenv('AUDIT_PROCESS') === 'worker') {
        $schedule->command('comms:erasure:advance')->everySecond();
    }
});

Artisan::command('comms:erasure:advance', function (
    \FlexCrm\Modules\Audit\Infrastructure\Security\AuditProcessScope $scopes,
    \FlexCrm\Modules\Messenger\Infrastructure\Erasure\ErasureWorker $worker,
): void {
    $worker->handle($scopes->resolve());
});
