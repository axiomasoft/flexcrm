<?php

declare(strict_types=1);

use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalSlotTariffMiddleware;
use FlexCrm\Verticals\Construction\Presentation\Http\Controllers\ConstructionController;
use FlexCrm\Verticals\Construction\Presentation\Http\Middleware\ConstructionHttpBoundary;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/apps/construction')->middleware([
    'api', ConstructionHttpBoundary::class, VerticalSlotTariffMiddleware::class.':construction',
])->controller(ConstructionController::class)->group(static function (): void {
    Route::middleware('throttle:api-read')->group(static function (): void {
        Route::get('objects', 'objects');
        Route::get('work-orders', 'orders');
        Route::get('ks-acts', 'acts');
    });
    Route::middleware('throttle:api-write')->group(static function (): void {
        Route::post('objects', 'createObject');
        Route::patch('objects/{id}', 'updateObject')->whereUuid('id');
        Route::post('requests', 'createRequest');
        Route::post('work-orders', 'createOrder');
        Route::post('works', 'recordWork');
        Route::post('estimates/{id}/validate', 'validateEstimate')->whereUuid('id');
        Route::post('ks-acts', 'createAct');
        Route::post('ks-acts/{id}/review', 'reviewAct')->whereUuid('id');
        Route::post('ks-acts/{id}/sign', 'reserveAct')->whereUuid('id');
    });
});
