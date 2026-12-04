<?php

declare(strict_types=1);

use FlexCrm\Modules\Collab\Infrastructure\Providers\EditorProServiceProvider;
use FlexCrm\Modules\Collab\Infrastructure\Providers\OfficeCollabServiceProvider;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Providers\DocumentTemplatesServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentAclAndHoldServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentVaultServiceProvider;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Providers\SpreadsheetsScopeServiceProvider;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Providers\SpreadsheetsServiceProvider;
use Illuminate\Support\ServiceProvider;
use Packman\PackmanServiceProvider;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Runtime\FrameToken;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Vaulter\AzGuard\VaulterAzGuardServiceProvider;
use Vaulter\Collaboration\VaulterCollaborationServiceProvider;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\EditorPro\Review\EditorProReviewServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\Sheets\VaulterSheetsServiceProvider;
use Vaulter\VaulterServiceProvider;
use Vaulter\Webhooks\VaulterWebhooksServiceProvider;

if (!class_exists(FilesContextBoundaryServiceProvider::class, false)) {
    final class FilesContextBoundaryServiceProvider extends ServiceProvider
    {
        public function register(): void
        {
            $this->app->singleton(ContextRequestBoundary::class, static function ($app): ContextRequestBoundary {
                $runtime = $app->bound(TenantRuntime::class)
                    ? $app->make(TenantRuntime::class)
                    : new class implements TenantRuntime {
                        public function current(): ContextState
                        {
                            return ContextState::central(new Purpose('files:http'));
                        }

                        public function enter(Selection $selection, Purpose $purpose): FrameToken
                        {
                            return new FrameToken('files');
                        }

                        public function run(Selection $selection, Purpose $purpose, Closure $callback): mixed
                        {
                            return $callback($this->current());
                        }

                        public function restore(FrameToken $token): void {}
                    };

                return new ContextRequestBoundary(
                    $runtime,
                    $app,
                    static fn (): Selection => Selection::central(),
                );
            });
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
