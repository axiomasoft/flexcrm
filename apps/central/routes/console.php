<?php

declare(strict_types=1);

use FlexCrm\Modules\Billing\Presentation\Console\BilliumInvoiceCommand;
use FlexCrm\Modules\Entitlements\Infrastructure\Jobs\EnforceOverQuotaGraceJob;
use FlexCrm\Modules\Entitlements\Infrastructure\Jobs\SweepExpiredSeatLeasesJob;
use FlexCrm\Modules\Provisioning\Presentation\Console\BootstrapRolesCommand;
use FlexCrm\Modules\Provisioning\Presentation\Console\BuildTemplateCommand;
use FlexCrm\Modules\Provisioning\Presentation\Console\ProvisionTenantCommand;
use FlexCrm\Modules\Provisioning\Presentation\Console\RunFleetMigrationCommand;
use Illuminate\Console\Application;
use Illuminate\Support\Facades\Schedule;

$root = dirname(__DIR__, 3);
spl_autoload_register(static function (string $class) use ($root): void {
    $namespaces = [
        'FlexCrm\\Modules\\Provisioning\\' => '/modules/central/Provisioning/src/',
        'FlexCrm\\DbVerify\\' => '/tools/db-verify/src/',
    ];
    foreach ($namespaces as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $file = $root.$directory.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require_once $file;
            }
            return;
        }
    }
});

Application::starting(static fn (Application $artisan) => $artisan->resolveCommands([
    BilliumInvoiceCommand::class,
    BootstrapRolesCommand::class,
    BuildTemplateCommand::class,
    ProvisionTenantCommand::class,
    RunFleetMigrationCommand::class,
]));

// Central Control Plane scheduler (`ADR-N23`, `ADR-N36`, `ADR-N39`):
// Enforces single-server execution across replicas via `Schedule::alwaysOnOneServer()`.
if (class_exists(Schedule::class) && Schedule::getFacadeRoot() !== null) {
    Schedule::alwaysOnOneServer();

    Schedule::job(new EnforceOverQuotaGraceJob())
        ->everyFifteenMinutes()
        ->name('cp:entitlements:enforce-over-quota-grace')
        ->withoutOverlapping();

    Schedule::job(new SweepExpiredSeatLeasesJob())
        ->everyMinute()
        ->name('cp:entitlements:sweep-expired-seat-leases')
        ->withoutOverlapping();
}
