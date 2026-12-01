<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureFeatureLicensed;
use FlexCrm\Modules\TenantCommerce\Presentation\Http\Controllers\CommerceController;
use FlexCrm\Modules\TenantCommerce\Presentation\Http\Requests\CommerceHttpBoundary;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/commerce')->name('commerce.')
    ->middleware(['api', CommerceHttpBoundary::class, EnsureFeatureLicensed::class])
    ->group(static function (): void {
        foreach (['products' => 'products', 'price-lists' => 'prices', 'quotes' => 'quotes', 'orders' => 'orders'] as $path => $method) {
            Route::get($path, [CommerceController::class, $method])->middleware('throttle:api-read')->name($path.'.index');
            Route::get($path.'/{id}', [CommerceController::class, $method])->whereUuid('id')
                ->middleware('throttle:api-read')->name($path.'.show');
            Route::post($path, [CommerceController::class, $path === 'orders' ? 'createOrder' : $method])
                ->middleware('throttle:api-write')->name($path.'.store');
            Route::patch($path.'/{id}', [CommerceController::class, $method])->whereUuid('id')
                ->middleware('throttle:api-write')->name($path.'.update');
            Route::delete($path.'/{id}', [CommerceController::class, $method])->whereUuid('id')
                ->middleware('throttle:api-write')->name($path.'.destroy');
        }

        foreach (['stage', 'renegotiate', 'approve', 'convert'] as $operation) {
            Route::post('quotes/{id}/'.$operation, [CommerceController::class, 'quotes'])->whereUuid('id')
                ->defaults('operation', $operation)->middleware('throttle:api-write')->name('quotes.'.$operation);
        }
        Route::post('orders/{id}/changes', [CommerceController::class, 'orders'])->whereUuid('id')
            ->middleware('throttle:api-write')->name('orders.changes.store');

        foreach (['inventory', 'subscriptions', 'shipping', 'promotions', 'storefront'] as $module) {
            Route::get($module, [CommerceController::class, $module])->middleware('throttle:api-read')->name($module.'.index');
        }
    });
