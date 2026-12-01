<?php

declare(strict_types=1);

use FlexCrm\Modules\DynamicProcesses\Presentation\Api\Requests\SmartProcessHttpBoundary;
use FlexCrm\Modules\DynamicProcesses\Presentation\Api\SmartProcessEntityController as Entities;
use FlexCrm\Modules\DynamicProcesses\Presentation\Api\SmartProcessRecordController as Records;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/smart-processes')->middleware(SmartProcessHttpBoundary::class)->where([
    'slug' => '[a-z][a-z0-9_]{0,62}', 'id' => '[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}',
    'key' => '[a-z][a-z0-9_]{1,62}',
])->group(static function (): void {
    Route::middleware('throttle:api-read')->group(static function (): void {
        Route::get('entities', [Entities::class, 'index']);
        Route::get('entities/{slug}', [Entities::class, 'show']);
        Route::get('{slug}/records', [Records::class, 'index']);
        Route::get('{slug}/records/{id}', [Records::class, 'show']);
    });
    Route::middleware('throttle:api-write')->group(static function (): void {
        Route::post('entities', [Entities::class, 'store']);
        Route::patch('entities/{slug}', [Entities::class, 'update']);
        Route::delete('entities/{slug}', [Entities::class, 'destroy']);
        Route::patch('entities/{slug}/fields/{key}/index', [Entities::class, 'indexField']);
        Route::post('{slug}/records', [Records::class, 'store']);
        Route::patch('{slug}/records/{id}', [Records::class, 'update']);
        Route::delete('{slug}/records/{id}', [Records::class, 'destroy']);
        Route::post('{slug}/records/{id}/stage', [Records::class, 'move']);
    });
});
