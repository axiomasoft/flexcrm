<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Providers;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\AclReadConnection;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\VaulterSheetProjectionRepository;
use FlexCrm\Modules\Spreadsheets\Presentation\Console\SyncSpreadsheetsTariffCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

final class SpreadsheetsScopeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SheetTenantTransactions::class, static fn (Application $app): SheetTenantTransactions => new SheetTenantTransactions(
            $app->make(DatabaseManager::class),
            $app->make(OfficeFilesTransactionContext::class)->run(...),
            $app->make(TenantSqlGuard::class),
        ));
        $this->app->when(VaulterSheetProjectionRepository::class)->needs('$readConnection')
            ->give(static fn (Application $app) => $app->make(AclReadConnection::class)->forActor(...));
    }

    public function boot(): void
    {
        $this->commands([SyncSpreadsheetsTariffCommand::class]);
        if (config('database.connections.pgsql.username') === 'office_files_worker') {
            $this->callAfterResolving(Schedule::class, static fn (Schedule $schedule) =>
                $schedule->command(SyncSpreadsheetsTariffCommand::class)->everySecond());
        }
    }
}
