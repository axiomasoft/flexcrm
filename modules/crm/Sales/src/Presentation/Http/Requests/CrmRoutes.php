<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Requests;

use FlexCrm\Modules\Sales\Contracts\RecordType;
use FlexCrm\Modules\Sales\Infrastructure\Access\CrmHttpBoundary;
use Illuminate\Support\Facades\Route;

final class CrmRoutes
{
    public const UUID_REGEX = '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/';
    public const MARKETING_PREFIX = 'api/v1/crm/marketing';
    public const CAMPAIGNS_PREFIX = 'api/v1/crm/marketing/campaigns';
    public const CAMPAIGN_ATTRIBUTION_PATH = 'api/v1/crm/marketing/campaigns/{id}/attribution';

    public static function register(): void
    {
        Route::prefix('api/v1/crm')->middleware(['api', CrmHttpBoundary::class])->group(static function (): void {
            foreach ([
                'companies' => RecordType::Company, 'contacts' => RecordType::Contact,
                'pipelines' => RecordType::Pipeline, 'stages' => RecordType::Stage,
                'sources' => RecordType::Source, 'lost-reasons' => RecordType::LostReason,
                'companies/{parent}/requisites' => RecordType::Requisite,
                'requisites/{parent}/bank-accounts' => RecordType::BankAccount,
                'contacts/{parent}/companies' => RecordType::CompanyLink,
            ] as $path => $type) {
                if (in_array($type, [RecordType::Company, RecordType::Contact], true)) {
                    Route::post($path.'/merge-preview', [CrmRecordRequest::class, 'mergePreview'])->defaults('crmType', $type->value)->middleware('throttle:api-read');
                    Route::post($path.'/merge', [CrmRecordRequest::class, 'merge'])->defaults('crmType', $type->value)->middleware('throttle:api-write');
                    Route::post($path.'/duplicates', [CrmRecordRequest::class, 'checkDuplicates'])->defaults('crmType', $type->value)->middleware('throttle:api-read');
                }
                foreach (['index' => 'get', 'store' => 'post', 'show' => 'get', 'update' => 'patch', 'archive' => 'delete'] as $action => $method) {
                    $uri = in_array($action, ['index', 'store'], true) ? $path : $path.'/{id}';
                    Route::match([$method], $uri, [CrmRecordRequest::class, $action])
                        ->whereUuid(['id', 'parent'])->defaults('crmType', $type->value)
                        ->middleware($method === 'get' ? 'throttle:api-read' : 'throttle:api-write');
                }
            }
        });
    }
}
