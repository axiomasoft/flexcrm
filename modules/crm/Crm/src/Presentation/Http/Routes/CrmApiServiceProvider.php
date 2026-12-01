<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Presentation\Http\Routes;

use FlexCrm\Modules\Crm\Application\Consent\Ports\MarketingConsentStore;
use FlexCrm\Modules\Crm\Application\Consent\Ports\UnsubscribeTokenResolver;
use FlexCrm\Modules\Crm\Infrastructure\Access\CrmHttpBoundary;
use FlexCrm\Modules\Crm\Presentation\Http\Controllers\UnsubscribeController;
use FlexCrm\Modules\Crm\Presentation\Mcp\CrmMcpToolContributor;
use FlexCrm\Modules\Crm\Presentation\Wire\CrmWireOperationCatalog;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class CrmApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(CrmMcpToolContributor::class, 'crm.mcp_tool_contributors');
        $this->app->bind(CrmWireOperationCatalog::class, CrmWireOperationCatalog::load(...));
    }

    public function boot(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        if ($this->app->bound(MarketingConsentStore::class) && $this->app->bound(UnsubscribeTokenResolver::class)) {
            Route::post('/api/v1/crm/unsubscribe/{token}', UnsubscribeController::class)
                ->where('token', '[A-Za-z0-9_-]{32,128}')
                ->middleware(['api', CrmHttpBoundary::class, 'throttle:api-write'])
                ->name('crm.marketing.unsubscribe');
        }
    }
}
