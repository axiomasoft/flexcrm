<?php

declare(strict_types=1);

use FlexCrm\Modules\Billing\Presentation\Http\StorefrontController;
use FlexCrm\Modules\Identity\Presentation\AuthenticateIdentity;
use FlexCrm\Modules\Identity\Presentation\IdentityHttpBoundary;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/storefront')->name('storefront.')->controller(StorefrontController::class)->group(static function (): void {
    Route::get('catalog', 'catalog')->middleware('throttle:api-read')->name('catalog');
    Route::post('preview', 'preview')->middleware('throttle:api-read')->name('preview');
    Route::middleware([IdentityHttpBoundary::class, AuthenticateIdentity::class])->group(static function (): void {
        Route::get('orders', 'index')->middleware('throttle:api-read')->name('orders.index');
        Route::post('orders', 'place')->middleware('throttle:api-write')->name('orders.place');
        Route::get('orders/{order}', 'show')->whereUuid('order')->middleware('throttle:api-read')->name('orders.show');
        Route::post('orders/{order}/payment', 'pay')->whereUuid('order')->middleware('throttle:api-write')->name('orders.pay');
    });
});
