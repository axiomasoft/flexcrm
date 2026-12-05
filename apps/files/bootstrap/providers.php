<?php

declare(strict_types=1);

use FlexCrm\Modules\Collab\Infrastructure\Providers\EditorProServiceProvider;
use FlexCrm\Modules\Collab\Infrastructure\Providers\OfficeCollabServiceProvider;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Providers\DocumentTemplatesServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentAclAndHoldServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentVaultServiceProvider;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Providers\SpreadsheetsScopeServiceProvider;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Providers\SpreadsheetsServiceProvider;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexCrm\Files\FilesHttpTenantResolver;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\ServiceProvider;
use Packman\PackmanServiceProvider;
use Vaulter\AzGuard\VaulterAzGuardServiceProvider;
use Vaulter\Collaboration\VaulterCollaborationServiceProvider;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\EditorPro\Review\EditorProReviewServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\Sheets\VaulterSheetsServiceProvider;
use Vaulter\VaulterServiceProvider;
use Vaulter\Webhooks\VaulterWebhooksServiceProvider;

require_once __DIR__.'/FilesHttpTenantResolver.php';

if (!class_exists(FilesContextBoundaryServiceProvider::class, false)) {
    final class FilesContextBoundaryServiceProvider extends ServiceProvider
    {
        public function register(): void
        {
            FilesHttpTenantResolver::register($this->app);
        }

        public function boot(Kernel $kernel): void
        {
            CellHttpTenantAdmission::installMiddleware($kernel);
        }
    }
}

return [
    FilesContextBoundaryServiceProvider::class,
    SpreadsheetsScopeServiceProvider::class,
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
