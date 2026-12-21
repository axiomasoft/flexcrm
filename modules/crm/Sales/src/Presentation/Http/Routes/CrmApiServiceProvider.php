<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Routes;

use FlexCrm\Modules\Sales\Application\Actions\DispatchCampaignAction;
use FlexCrm\Modules\Sales\Application\Actions\EvaluateSegmentAction;
use FlexCrm\Modules\Sales\Application\Actions\PreviewDealCloseAction;
use FlexCrm\Modules\Sales\Application\Actions\ReadCampaignAttributionAction;
use FlexCrm\Modules\Sales\Application\Actions\RecordConsentEvidenceAction;
use FlexCrm\Modules\Sales\Application\Actions\SaveCampaignAction;
use FlexCrm\Modules\Sales\Application\Actions\SaveSegmentAction;
use FlexCrm\Modules\Sales\Application\Consent\Ports\MarketingConsentStore;
use FlexCrm\Modules\Sales\Application\Consent\Ports\UnsubscribeTokenResolver;
use FlexCrm\Modules\Sales\Application\Dtos\DispatchCampaignInput;
use FlexCrm\Modules\Sales\Application\Dtos\EvaluateSegmentInput;
use FlexCrm\Modules\Sales\Application\Queries\ListCampaignDeliveriesQuery;
use FlexCrm\Modules\Sales\Application\Queries\ListCampaignsQuery;
use FlexCrm\Modules\Sales\Application\Queries\ListSegmentsQuery;
use FlexCrm\Modules\Sales\Application\Queries\ReadCampaignQuery;
use FlexCrm\Modules\Sales\Application\Queries\ReadConsentHistoryQuery;
use FlexCrm\Modules\Sales\Application\Queries\ReadSegmentQuery;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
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
        foreach (['marketing_consents', 'marketing_suppressions', 'marketing_delivery_intents', 'crm_quote_snapshots'] as $table) {
            $guard?->register('tenant', 'crm', $table, 'company_id');
        }
        foreach (['activities', 'activity_targets', 'timeline', 'timeline_targets', 'deal_quotes', 'segments', 'segment_members', 'consent_evidence', 'marketing_consents', 'marketing_suppressions', 'marketing_delivery_intents', 'contacts'] as $table) {
            $guard?->register('tenant', 'sales', $table, 'company_id');
        }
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
                Route::get('marketing/segments', static function (Request $request, ListSegmentsQuery $query): JsonResponse {
                    $cursor = $request->query('cursor');
                    $limit = (int) $request->query('limit', 50);

                    return new JsonResponse(
                        ['data' => $query->execute(is_string($cursor) ? $cursor : null, $limit)],
                        200,
                        ['Cache-Control' => 'no-store'],
                    );
                })->name('crm.marketing.segments.list');
                Route::get('marketing/segments/{id}', static function (Request $request, string $id, ReadSegmentQuery $query): JsonResponse {
                    $versionParam = $request->query('version');
                    $version = is_numeric($versionParam) ? (int) $versionParam : null;

                    return new JsonResponse(
                        ['data' => $query->execute($id, $version)],
                        200,
                        ['Cache-Control' => 'no-store'],
                    );
                })->whereUuid('id')->name('crm.marketing.segments.read');
                Route::post('marketing/segments/{id}/evaluate', static function (Request $request, string $id, EvaluateSegmentAction $action): JsonResponse {
                    $input = CrmEndpointInput::body($request, [
                        'version' => ['required', 'integer', 'between:1,2147483647'],
                        'channel' => ['required', 'string', 'in:email,sms,messenger,voice'],
                        'purpose' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_.-]{1,63}\z/'],
                        'listId' => ['required', 'uuid'],
                        'cursor' => ['nullable', 'uuid'],
                        'limit' => ['nullable', 'integer', 'between:1,200'],
                    ]);

                    return new JsonResponse(
                        ['data' => $action->execute(new EvaluateSegmentInput(
                            segmentId: $id,
                            version: (int) $input['version'],
                            channel: (string) $input['channel'],
                            purpose: (string) $input['purpose'],
                            listId: (string) $input['listId'],
                            cursor: isset($input['cursor']) ? (string) $input['cursor'] : null,
                            limit: isset($input['limit']) ? (int) $input['limit'] : 100,
                        ))],
                        200,
                        ['Cache-Control' => 'no-store'],
                    );
                })->whereUuid('id')->name('crm.marketing.segments.evaluate');
                Route::get('marketing/consents', static function (Request $request, ReadConsentHistoryQuery $query): JsonResponse {
                    $recipientId = (string) $request->query('recipientId', '');
                    $listId = (string) $request->query('listId', '');
                    $channel = $request->query('channel');
                    $purpose = $request->query('purpose');
                    $cursor = $request->query('cursor');
                    $limit = (int) $request->query('limit', 50);

                    return new JsonResponse(
                        ['data' => $query->execute(
                            recipientId: $recipientId,
                            listId: $listId,
                            channel: is_string($channel) ? $channel : null,
                            purpose: is_string($purpose) ? $purpose : null,
                            cursor: is_string($cursor) ? $cursor : null,
                            limit: $limit,
                        )],
                        200,
                        ['Cache-Control' => 'no-store'],
                    );
                })->name('crm.marketing.consents.history');
                Route::get('marketing/campaigns', static function (Request $request, ListCampaignsQuery $query): JsonResponse {
                    $state = $request->query('state');
                    $cursor = $request->query('cursor');
                    $limit = (int) $request->query('limit', 50);

                    return new JsonResponse(
                        ['data' => $query->execute(
                            state: is_string($state) ? $state : null,
                            cursor: is_string($cursor) ? $cursor : null,
                            limit: $limit,
                        )],
                        200,
                        ['Cache-Control' => 'no-store'],
                    );
                })->name('crm.marketing.campaigns.list');
                Route::get('marketing/campaigns/{id}', static function (string $id, ReadCampaignQuery $query): JsonResponse {
                    return new JsonResponse(
                        ['data' => $query->execute($id)],
                        200,
                        ['Cache-Control' => 'no-store'],
                    );
                })->whereUuid('id')->name('crm.marketing.campaigns.read');
                Route::get('marketing/campaigns/{id}/deliveries', static function (Request $request, string $id, ListCampaignDeliveriesQuery $query): JsonResponse {
                    $state = $request->query('state');
                    $cursor = $request->query('cursor');
                    $limit = (int) $request->query('limit', 50);

                    return new JsonResponse(
                        ['data' => $query->execute(
                            campaignId: $id,
                            state: is_string($state) ? $state : null,
                            cursor: is_string($cursor) ? $cursor : null,
                            limit: $limit,
                        )],
                        200,
                        ['Cache-Control' => 'no-store'],
                    );
                })->whereUuid('id')->name('crm.marketing.campaigns.deliveries');
                Route::get('marketing/campaigns/{id}/attribution', static function (Request $request, string $id, ReadCampaignAttributionAction $action): JsonResponse {
                    $from = $request->query('from');
                    $until = $request->query('until');
                    $channel = $request->query('channel');
                    $cursor = $request->query('cursor');
                    $limit = $request->query('limit');
                    $limitInt = is_numeric($limit) ? (int) $limit : 25;

                    return new JsonResponse(
                        ['data' => $action->execute(
                            campaignId: $id,
                            from: is_string($from) && $from !== '' ? $from : null,
                            until: is_string($until) && $until !== '' ? $until : null,
                            channel: is_string($channel) && $channel !== '' ? $channel : null,
                            cursor: is_string($cursor) && $cursor !== '' ? $cursor : null,
                            limit: $limitInt,
                        )],
                        200,
                        ['Cache-Control' => 'no-store'],
                    );
                })->whereUuid('id')->name('crm.marketing.campaigns.attribution');
            });
            Route::middleware('throttle:api-write')->group(static function (): void {
                Route::post('marketing/segments', static function (Request $request, SaveSegmentAction $action, ScopedDatabasePort $db): JsonResponse {
                    $input = CrmEndpointInput::body($request, [
                        'name' => ['required', 'string', 'max:200'],
                        'mode' => ['required', 'string', 'in:rules,static'],
                        'rule' => ['nullable', 'array'],
                        'staticContactIds' => ['nullable', 'array'],
                        'staticContactIds.*' => ['uuid'],
                    ]);
                    $actorId = $db->isActive() ? ($db->scope()->actorId ?? UuidV7::generate()) : UuidV7::generate();

                    return new JsonResponse(
                        ['data' => $action->create(
                            name: (string) $input['name'],
                            mode: (string) $input['mode'],
                            ownerId: $actorId,
                            rule: isset($input['rule']) && is_array($input['rule']) ? $input['rule'] : null,
                            staticContactIds: isset($input['staticContactIds']) && is_array($input['staticContactIds'])
                                ? array_values(array_map('strval', $input['staticContactIds']))
                                : [],
                        )],
                        201,
                        ['Cache-Control' => 'no-store'],
                    );
                })->name('crm.marketing.segments.create');
                Route::patch('marketing/segments/{id}', static function (Request $request, string $id, SaveSegmentAction $action, ScopedDatabasePort $db): JsonResponse {
                    $input = CrmEndpointInput::body($request, [
                        'expectedVersion' => ['required', 'integer', 'between:1,2147483647'],
                        'name' => ['nullable', 'string', 'max:200'],
                        'rule' => ['nullable', 'array'],
                        'staticContactIds' => ['nullable', 'array'],
                        'staticContactIds.*' => ['uuid'],
                    ]);
                    $actorId = $db->isActive() ? ($db->scope()->actorId ?? UuidV7::generate()) : UuidV7::generate();

                    return new JsonResponse(
                        ['data' => $action->update(
                            segmentId: $id,
                            expectedVersion: (int) $input['expectedVersion'],
                            actorId: $actorId,
                            name: isset($input['name']) ? (string) $input['name'] : null,
                            rule: isset($input['rule']) && is_array($input['rule']) ? $input['rule'] : null,
                            staticContactIds: isset($input['staticContactIds']) && is_array($input['staticContactIds'])
                                ? array_values(array_map('strval', $input['staticContactIds']))
                                : null,
                        )],
                        200,
                        ['Cache-Control' => 'no-store'],
                    );
                })->whereUuid('id')->name('crm.marketing.segments.update');
                Route::post('marketing/consents', static function (Request $request, RecordConsentEvidenceAction $action): JsonResponse {
                    $input = CrmEndpointInput::body($request, [
                        'recipientId' => ['required', 'uuid'],
                        'listId' => ['required', 'uuid'],
                        'channel' => ['required', 'string', 'in:email,sms,messenger,voice'],
                        'purpose' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_.-]{1,63}\z/'],
                        'action' => ['required', 'string', 'in:grant,revoke'],
                        'policyVersion' => ['required', 'string', 'max:96'],
                        'evidenceRef' => ['required', 'uuid'],
                        'destinationAddress' => ['nullable', 'string', 'max:320'],
                        'destinationKeyVersion' => ['nullable', 'integer', 'min:1'],
                        'suppressionReason' => ['nullable', 'string', 'in:unsubscribe,hard_bounce,complaint'],
                        'operationId' => ['nullable', 'uuid'],
                        'effectiveAt' => ['nullable', 'string'],
                    ]);

                    return new JsonResponse(
                        ['data' => $action->execute(
                            recipientId: (string) $input['recipientId'],
                            listId: (string) $input['listId'],
                            channel: (string) $input['channel'],
                            purpose: (string) $input['purpose'],
                            action: (string) $input['action'],
                            policyVersion: (string) $input['policyVersion'],
                            evidenceRef: (string) $input['evidenceRef'],
                            destinationAddress: isset($input['destinationAddress']) ? (string) $input['destinationAddress'] : null,
                            destinationKeyVersion: isset($input['destinationKeyVersion']) ? (int) $input['destinationKeyVersion'] : 1,
                            suppressionReason: isset($input['suppressionReason']) ? (string) $input['suppressionReason'] : null,
                            operationId: isset($input['operationId']) ? (string) $input['operationId'] : null,
                            effectiveAt: isset($input['effectiveAt']) ? (string) $input['effectiveAt'] : null,
                        )],
                        201,
                        ['Cache-Control' => 'no-store'],
                    );
                })->name('crm.marketing.consents.record');
                Route::post('marketing/campaigns', static function (Request $request, SaveCampaignAction $action, ScopedDatabasePort $db): JsonResponse {
                    $input = CrmEndpointInput::body($request, [
                        'name' => ['required', 'string', 'max:200'],
                        'segmentId' => ['required', 'uuid'],
                        'segmentVersion' => ['required', 'integer', 'between:1,2147483647'],
                        'listId' => ['required', 'uuid'],
                        'purpose' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_.-]{1,63}\z/'],
                        'channel' => ['required', 'string', 'in:email,sms,messenger,voice'],
                        'templateRevisionId' => ['nullable', 'uuid'],
                        'scheduledAt' => ['nullable', 'string'],
                    ]);
                    $actorId = $db->isActive() ? ($db->scope()->actorId ?? UuidV7::generate()) : UuidV7::generate();

                    return new JsonResponse(
                        ['data' => $action->create(
                            name: (string) $input['name'],
                            segmentId: (string) $input['segmentId'],
                            segmentVersion: (int) $input['segmentVersion'],
                            ownerId: $actorId,
                            listId: (string) $input['listId'],
                            channel: (string) $input['channel'],
                            purpose: (string) $input['purpose'],
                            templateRevisionId: isset($input['templateRevisionId']) ? (string) $input['templateRevisionId'] : null,
                            scheduledAt: isset($input['scheduledAt']) ? (string) $input['scheduledAt'] : null,
                        )],
                        201,
                        ['Cache-Control' => 'no-store'],
                    );
                })->name('crm.marketing.campaigns.create');
                Route::patch('marketing/campaigns/{id}', static function (Request $request, string $id, SaveCampaignAction $action): JsonResponse {
                    $input = CrmEndpointInput::body($request, [
                        'expectedVersion' => ['required', 'integer', 'between:1,2147483647'],
                        'name' => ['nullable', 'string', 'max:200'],
                        'templateRevisionId' => ['nullable', 'uuid'],
                        'segmentVersion' => ['nullable', 'integer', 'between:1,2147483647'],
                        'scheduledAt' => ['nullable', 'string'],
                    ]);

                    return new JsonResponse(
                        ['data' => $action->update(
                            campaignId: $id,
                            expectedVersion: (int) $input['expectedVersion'],
                            templateRevisionId: isset($input['templateRevisionId']) ? (string) $input['templateRevisionId'] : null,
                            segmentVersion: isset($input['segmentVersion']) ? (int) $input['segmentVersion'] : null,
                            scheduledAt: isset($input['scheduledAt']) ? (string) $input['scheduledAt'] : null,
                            name: isset($input['name']) ? (string) $input['name'] : null,
                        )],
                        200,
                        ['Cache-Control' => 'no-store'],
                    );
                })->whereUuid('id')->name('crm.marketing.campaigns.update');
                Route::post('marketing/campaigns/{id}/commands', static function (Request $request, string $id, DispatchCampaignAction $action): JsonResponse {
                    $input = CrmEndpointInput::body($request, [
                        'action' => ['required', 'string', 'in:test,start,pause,resume,cancel,retry_failed'],
                        'expectedVersion' => ['required', 'integer', 'between:1,2147483647'],
                        'fixtureId' => ['nullable', 'string', 'max:128'],
                        'previewDigest' => ['nullable', 'string', 'max:128'],
                        'failedAttemptIds' => ['nullable', 'array'],
                        'failedAttemptIds.*' => ['uuid'],
                        'operationId' => ['nullable', 'uuid'],
                        'variables' => ['nullable', 'array'],
                    ]);

                    $result = $action->execute(new DispatchCampaignInput(
                        campaignId: $id,
                        action: (string) $input['action'],
                        expectedVersion: (int) $input['expectedVersion'],
                        fixtureId: isset($input['fixtureId']) ? (string) $input['fixtureId'] : null,
                        previewDigest: isset($input['previewDigest']) ? (string) $input['previewDigest'] : null,
                        failedAttemptIds: isset($input['failedAttemptIds']) && is_array($input['failedAttemptIds'])
                            ? array_values(array_map('strval', $input['failedAttemptIds']))
                            : [],
                        operationId: isset($input['operationId']) ? (string) $input['operationId'] : null,
                        variables: isset($input['variables']) && is_array($input['variables'])
                            ? array_map('strval', $input['variables'])
                            : [],
                    ));

                    return new JsonResponse(
                        ['data' => $result['data']],
                        $result['status'],
                        ['Cache-Control' => 'no-store'],
                    );
                })->whereUuid('id')->name('crm.marketing.campaigns.command');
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
}
