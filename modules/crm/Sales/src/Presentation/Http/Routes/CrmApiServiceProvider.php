<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Routes;

use FlexCrm\Modules\Sales\Application\Actions\PreviewDealCloseAction;
use FlexCrm\Modules\Sales\Application\Consent\Ports\MarketingConsentStore;
use FlexCrm\Modules\Sales\Application\Consent\Ports\UnsubscribeTokenResolver;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Sales\Contracts\QuoteSnapshotStore;
use FlexCrm\Modules\Sales\Infrastructure\Access\CrmHttpBoundary;
use FlexCrm\Modules\Sales\Infrastructure\Consent\EncryptedUnsubscribeTokens;
use FlexCrm\Modules\Sales\Infrastructure\Consent\PgMarketingConsentStore;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgQuoteSnapshotRepository;
use FlexCrm\Modules\Sales\Presentation\Http\Controllers\ActivityController;
use FlexCrm\Modules\Sales\Presentation\Http\Controllers\ConvertConversationController;
use FlexCrm\Modules\Sales\Presentation\Http\Controllers\CrmEndpointInput;
use FlexCrm\Modules\Sales\Presentation\Http\Controllers\DealQuoteController;
use FlexCrm\Modules\Sales\Presentation\Http\Controllers\RelationController;
use FlexCrm\Modules\Sales\Presentation\Http\Controllers\UnsubscribeController;
use FlexCrm\Modules\Sales\Presentation\Wire\CrmWireOperationCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class CrmApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CrmWireOperationCatalog::class, CrmWireOperationCatalog::load(...));
        $this->app->bind(MarketingConsentStore::class, PgMarketingConsentStore::class);
        $this->app->bind(UnsubscribeTokenResolver::class, EncryptedUnsubscribeTokens::class);
        $this->app->bind(QuoteSnapshotStore::class, PgQuoteSnapshotRepository::class);
    }

    public function boot(?TenantSqlGuard $guard = null): void
    {
        $this->registerSqlGuards($guard);
        if ($this->app->routesAreCached()) {
            return;
        }

        Route::prefix('api/v1/crm')->middleware(['api', CrmHttpBoundary::class])->group(static function (): void {
            Route::middleware('throttle:api-read')->group(static function (): void {
                Route::get('deals/{parent}/quotes', [DealQuoteController::class, 'read'])->whereUuid('parent');
                Route::get('deals/{parent}/quotes/{id}', [DealQuoteController::class, 'read'])->whereUuid(['parent', 'id']);
                Route::get('activities', [ActivityController::class, 'index']);
                Route::get('activities/{id}', [ActivityController::class, 'show'])->whereUuid('id');
                Route::get('relations', [RelationController::class, 'index']);
                Route::get('relations/{id}', [RelationController::class, 'show'])->whereUuid('id');
                Route::post('deals/{id}/close-preview', static function (Request $request, string $id, PreviewDealCloseAction $preview): JsonResponse {
                    $input = CrmEndpointInput::body($request, [
                        'targetStageId' => ['required', 'uuid'],
                        'expectedVersion' => ['required', 'integer', 'between:1,2147483647'],
                    ]);

                    return new JsonResponse(
                        $preview->execute(strtolower($id), strtolower((string) $input['targetStageId']), (int) $input['expectedVersion']),
                        200,
                        ['Cache-Control' => 'no-store'],
                    );
                })->whereUuid('id')->name('crm.deals.close_preview');
                MarketingRoutes::reads();
            });
            Route::middleware('throttle:api-write')->group(static function (): void {
                MarketingRoutes::writes();
                Route::post('deals/{parent}/quotes', [DealQuoteController::class, 'write'])->whereUuid('parent');
                Route::match(['PATCH', 'DELETE'], 'deals/{parent}/quotes/{id}', [DealQuoteController::class, 'write'])->whereUuid(['parent', 'id']);
                Route::patch('activities/{id}', [ActivityController::class, 'update'])->whereUuid('id');
                Route::delete('activities/{id}', [ActivityController::class, 'delete'])->whereUuid('id');
                Route::patch('relations/{id}', [RelationController::class, 'update'])->whereUuid('id');
                Route::delete('relations/{id}', [RelationController::class, 'delete'])->whereUuid('id');
                Route::post('conversations/{id}/convert', ConvertConversationController::class)->whereUuid('id');
                Route::post('unsubscribe/{token}', UnsubscribeController::class)
                    ->where('token', EncryptedUnsubscribeTokens::TOKEN_PATTERN)->name('crm.marketing.unsubscribe');
            });
        });
    }

    private function registerSqlGuards(?TenantSqlGuard $guard): void
    {
        foreach (['marketing_consents', 'marketing_suppressions', 'marketing_delivery_intents', 'crm_quote_snapshots'] as $table) {
            $guard?->register('tenant', 'crm', $table, 'company_id');
        }
        foreach (['activities', 'activity_targets', 'timeline', 'timeline_targets', 'deal_quotes', 'segments', 'segment_members', 'consent_evidence', 'marketing_consents', 'marketing_suppressions', 'marketing_delivery_intents', 'contacts'] as $table) {
            $guard?->register('tenant', 'sales', $table, 'company_id');
        }
    }
}
