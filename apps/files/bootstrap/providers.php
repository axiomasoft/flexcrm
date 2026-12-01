<?php

declare(strict_types=1);

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Providers\DocumentTemplatesServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentAclAndHoldServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentVaultServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\AclReadConnection;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\OfficeCollab\Application\Revocation\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionChanged;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Providers\EditorProServiceProvider;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Providers\OfficeCollabServiceProvider;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\CollaborationTariffRevocations;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SignedSheetEntitlements;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\VaulterSheetProjectionRepository;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Providers\SpreadsheetsServiceProvider;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Packman\PackmanServiceProvider;
use Vaulter\AzGuard\VaulterAzGuardServiceProvider;
use Vaulter\Collaboration\VaulterCollaborationServiceProvider;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\EditorPro\Review\EditorProReviewServiceProvider;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\Sheets\VaulterSheetsServiceProvider;
use Vaulter\VaulterServiceProvider;
use Vaulter\Webhooks\VaulterWebhooksServiceProvider;

spl_autoload_register(static function (string $class): void {
    foreach (['OfficeCollab', 'Spreadsheets', 'DocumentTemplates'] as $module) {
        $prefix = 'FlexCrm\\Modules\\'.$module.'\\';
        if (str_starts_with($class, $prefix)) {
            $path = dirname(__DIR__, 3).'/modules/files/'.$module.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($path)) {
                require_once $path;
            }

            return;
        }
    }
    foreach (['FlexCrm\\Modules\\DocumentVault\\', 'DocumentVault\\Infrastructure\\Vaulter\\'] as $prefix) {
        if (str_starts_with($class, $prefix)) {
            $base = $prefix === 'DocumentVault\\Infrastructure\\Vaulter\\' ? '/Infrastructure/Vaulter/' : '/';
            $path = dirname(__DIR__, 3).'/modules/files/DocumentVault/src'.$base.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($path)) {
                require_once $path;
            }
        }
    }
});

if (!class_exists(FilesSheetsScopeServiceProvider::class, false)) {
    final class FilesSheetsScopeServiceProvider extends ServiceProvider
    {
        public function register(): void
        {
            $this->app->bind(SheetTenantTransactions::class, static fn (Application $app) => new SheetTenantTransactions(
                $app->make(DatabaseManager::class),
                $app->make(OfficeFilesTransactionContext::class)->run(...),
                $app->make(TenantSqlGuard::class),
            ));
            $this->app->when(VaulterSheetProjectionRepository::class)->needs('$readConnection')
                ->give(static fn (Application $app) => $app->make(AclReadConnection::class)->forActor(...));
        }

        public function boot(): void
        {
            $this->commands([FilesSheetsTariffCommand::class]);
            if (config('database.connections.pgsql.username') === 'office_files_worker') {
                $this->callAfterResolving(Schedule::class, static fn (Schedule $schedule) =>
                    $schedule->command(FilesSheetsTariffCommand::class)->everySecond());
            }
        }
    }
}

if (!class_exists(FilesSheetsTariffCommand::class, false)) {
    final class FilesSheetsTariffCommand extends Command
    {
        protected $signature = 'files:sheets:reconcile-tariff {--listen : Listen for Central policy epoch events}';

        protected $description = 'Revoke Sheet room credentials when the Sheets tariff is disabled';

        public function handle(
            DatabaseManager $database,
            SignedSheetEntitlements $entitlements,
            FourVectorPermissionVersionService $versions,
            Factory $redis,
        ): int {
            $db = $database->connection('pgsql');
            if ($db->getConfig('username') !== 'office_files_worker' || $db->transactionLevel() !== 0) {
                $this->error('Sheets tariff reconciliation requires an idle Files worker connection.');

                return self::FAILURE;
            }
            $revoke = static function (string $account) use ($db, $entitlements, $versions): void {
                $decision = $entitlements->current($account);
                if ($decision === null || $decision['allowed']) {
                    return;
                }
                $changes = $db->transaction(static fn (Connection $tx): array => $tx->select(
                    'SELECT * FROM files.collab_apply_tariff_epoch(?::uuid, ?::bigint)', [$account, $decision['epoch']], false,
                ));
                $versions->deliverCommitted($db, array_map(static fn (object $row): PermissionChanged => new PermissionChanged(
                    $row->company_id, PermissionScope::forVector('global'), (int) $row->permission_version,
                ), $changes));
            };
            foreach ($db->select('SELECT files.collab_tariff_accounts() AS account_id', [], false) as $row) {
                $revoke($row->account_id);
            }
            if ($this->option('listen')) {
                $versions->reconcile($db);
                $redis->connection('collab_policy_events')->subscribe(
                    [CollaborationTariffRevocations::CHANNEL],
                    static function (string $payload) use ($revoke): void {
                        try {
                            $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
                        } catch (JsonException) {
                            return;
                        }
                        $account = $event['account_id'] ?? null;
                        if (PermissionScope::isUuid($account)) {
                            $revoke($account);
                        }
                    },
                );

                return self::FAILURE;
            }

            return self::SUCCESS;
        }
    }
}

return [
    FilesSheetsScopeServiceProvider::class,
    DocumentVaultServiceProvider::class,
    DocumentAclAndHoldServiceProvider::class,
    OfficeCollabServiceProvider::class,
    EditorProServiceProvider::class,
    SpreadsheetsServiceProvider::class,
    DocumentTemplatesServiceProvider::class,
    PackmanServiceProvider::class,
    VaulterServiceProvider::class,
    VaulterMediaServiceProvider::class,
    VaulterDriveServiceProvider::class,
    VaulterAzGuardServiceProvider::class,
    VaulterDocumentsServiceProvider::class,
    EditorProReviewServiceProvider::class,
    VaulterCollaborationServiceProvider::class,
    VaulterSheetsServiceProvider::class,
    ...(class_exists(VaulterWebhooksServiceProvider::class) ? [VaulterWebhooksServiceProvider::class] : []),
];
