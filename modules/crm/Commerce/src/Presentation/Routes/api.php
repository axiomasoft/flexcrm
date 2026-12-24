<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureFeatureLicensed;
use FlexCrm\Modules\Commerce\Presentation\Http\Controllers\CommerceController;
use FlexCrm\Modules\Commerce\Presentation\Http\Requests\CommerceHttpBoundary;
use FlexCrm\Modules\Commerce\Presentation\Http\Requests\CommerceOperationAccess;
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
        Route::post('orders/{id}/reconcile-stock', [\FlexCrm\Modules\Commerce\Application\Actions\ReconcileStockOrderAction::class, '__invoke'])->whereUuid('id')
            ->middleware(['throttle:api-write', CommerceOperationAccess::class])->name('orders.reconcile_stock');
        Route::post('orders/{id}/payments', [\FlexCrm\Modules\Commerce\Application\Actions\StartOrderPaymentAction::class, '__invoke'])->whereUuid('id')
            ->middleware(['throttle:api-write', CommerceOperationAccess::class])->name('orders.payments.start');
        Route::get('orders/{id}/payments/{attemptId}', [\FlexCrm\Modules\Commerce\Application\Queries\ReadOrderPaymentAttemptQuery::class, '__invoke'])->whereUuid(['id', 'attemptId'])
            ->middleware(['throttle:api-read', CommerceOperationAccess::class])->name('orders.payments.show');
        Route::get('orders/{id}/returns', [\FlexCrm\Modules\Commerce\Application\Queries\ListOrderReturnsQuery::class, '__invoke'])->whereUuid('id')
            ->middleware(['throttle:api-read', CommerceOperationAccess::class])->name('orders.returns.index');
        Route::post('orders/{id}/returns', [\FlexCrm\Modules\Commerce\Application\Actions\ReturnOrderLinesAction::class, '__invoke'])->whereUuid('id')
            ->middleware(['throttle:api-write', CommerceOperationAccess::class])->name('orders.returns.store');
        Route::post('orders/{id}/returns/{returnId}/receive', [\FlexCrm\Modules\Commerce\Application\Actions\ReceiveOrderReturnAction::class, '__invoke'])->whereUuid(['id', 'returnId'])
            ->middleware(['throttle:api-write', CommerceOperationAccess::class])->name('orders.returns.receive');

        Route::get('stock-documents', [CommerceController::class, 'inventory'])->middleware('throttle:api-read')->name('stock_documents.list');
        Route::post('stock-documents', [CommerceController::class, 'inventory'])->middleware('throttle:api-write')->name('stock_documents.create');
        Route::get('stock-documents/{id}', [CommerceController::class, 'inventory'])->whereUuid('id')->middleware('throttle:api-read')->name('stock_documents.read');
        Route::patch('stock-documents/{id}', [CommerceController::class, 'inventory'])->whereUuid('id')->middleware('throttle:api-write')->name('stock_documents.update');
        foreach (['post','receive','cancel','reverse'] as $operation) Route::post('stock-documents/{id}/'.$operation, [CommerceController::class, 'inventory'])->whereUuid('id')->defaults('operation',$operation)->middleware('throttle:api-write')->name('stock_documents.'.$operation);
        Route::post('stock-documents/{id}/preview-variance', [\FlexCrm\Modules\Commerce\Application\Actions\PreviewStockVarianceAction::class, '__invoke'])->whereUuid('id')->middleware(['throttle:api-write', CommerceOperationAccess::class])->name('stock_documents.preview_variance');
        Route::get('inventory-operations/{id}', [CommerceController::class, 'inventory'])->whereUuid('id')->defaults('operation','operation_status')->middleware('throttle:api-read')->name('inventory.operation_status');
        foreach (['inventory', 'subscriptions', 'shipping', 'promotions', 'storefront'] as $module) {
            Route::get($module, [CommerceController::class, $module])->middleware('throttle:api-read')->name($module.'.index');
        }
    });

Route::prefix('api/v1/public/store')->name('commerce.public.')
    ->middleware(['api'])
    ->group(static function (): void {
        Route::get('catalog', [CommerceController::class, 'storefront'])->middleware('throttle:api-read')->name('catalog');
        Route::get('catalog/{product}', [CommerceController::class, 'storefront'])->middleware('throttle:api-read')->name('product');
        Route::post('cart/quote', [CommerceController::class, 'storefront'])->middleware('throttle:api-write')->name('cart_quote');
        Route::post('checkout', [CommerceController::class, 'storefront'])->middleware('throttle:api-write')->name('checkout');
        Route::get('orders/{receipt}', [CommerceController::class, 'storefront'])->middleware('throttle:api-read')->name('order_status');
    });
