<?php

declare(strict_types=1);

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentAclAndHoldServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentVaultServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Providers\OfficeCollabServiceProvider;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Providers\SpreadsheetsServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Packman\PackmanServiceProvider;
use Vaulter\AzGuard\VaulterAzGuardServiceProvider;
use Vaulter\Collaboration\VaulterCollaborationServiceProvider;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\Sheets\VaulterSheetsServiceProvider;
use Vaulter\VaulterServiceProvider;
use Vaulter\Webhooks\VaulterWebhooksServiceProvider;

spl_autoload_register(static function (string $class): void {
    foreach (['OfficeCollab', 'Spreadsheets'] as $module) {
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
        }
    }
}

return [
    FilesSheetsScopeServiceProvider::class,
    DocumentVaultServiceProvider::class,
    DocumentAclAndHoldServiceProvider::class,
    OfficeCollabServiceProvider::class,
    SpreadsheetsServiceProvider::class,
    PackmanServiceProvider::class,
    VaulterServiceProvider::class,
    VaulterMediaServiceProvider::class,
    VaulterDriveServiceProvider::class,
    VaulterAzGuardServiceProvider::class,
    VaulterDocumentsServiceProvider::class,
    VaulterCollaborationServiceProvider::class,
    VaulterSheetsServiceProvider::class,
    ...(class_exists(VaulterWebhooksServiceProvider::class) ? [VaulterWebhooksServiceProvider::class] : []),
];
