<?php

declare(strict_types=1);

use FlexCrm\Modules\VerticalHost\Presentation\Http\Controllers\SiblingConnectionStatusController;
use FlexCrm\Modules\VerticalHost\Presentation\Http\Controllers\VerticalLifecycleController;
use FlexCrm\Modules\VerticalHost\Presentation\Http\Requests\VerticalHttpBoundary;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', VerticalHttpBoundary::class])->group(static function (): void {
    Route::get('federated/v1/connection/status', [SiblingConnectionStatusController::class, 'show'])
        ->middleware('throttle:api-read');
});

Route::prefix('api/v1')->middleware(['api', VerticalHttpBoundary::class])->group(static function (): void {
    Route::get('admin/installations/aifina/diagnostics', [SiblingConnectionStatusController::class, 'diagnostics'])
        ->middleware('throttle:api-read');
    Route::get('verticals', [VerticalLifecycleController::class, 'index'])->middleware('throttle:api-read');
    foreach (['enable', 'disable', 'upgrade', 'purge'] as $action) {
        Route::post('verticals/{slug}/'.$action, [VerticalLifecycleController::class, $action])
            ->where('slug', '[a-z][a-z0-9_]{1,30}')->middleware('throttle:api-write');
    }
    Route::post('exports/vertical/{slot}', [VerticalLifecycleController::class, 'export'])
        ->where('slot', 'app:[a-z][a-z0-9_]{1,30}')->middleware('throttle:api-write');
});
