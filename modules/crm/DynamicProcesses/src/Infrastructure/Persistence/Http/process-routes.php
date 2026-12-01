<?php

declare(strict_types=1);

use FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Http\WorkflowCatalogController as Catalog;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Http\WorkflowExecutionController as Execution;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Http\WorkflowHttpBoundary;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/processes')->middleware(['api', WorkflowHttpBoundary::class])->group(static function (): void {
    Route::middleware('throttle:api-read')->group(static function (): void {
        Route::get('approvals', [Execution::class, 'approvals']);
        Route::get('incidents', [Execution::class, 'incidents']);
        Route::get('instances/{id}', [Execution::class, 'show'])->whereUuid('id');
        Route::get('{catalog}', [Catalog::class, 'index'])->whereIn('catalog', ['definitions', 'drafts', 'templates']);
        Route::get('{catalog}/{id}', [Catalog::class, 'show'])->whereIn('catalog', ['definitions', 'drafts', 'templates'])->whereUuid('id');
    });
    Route::middleware('throttle:api-write')->group(static function (): void {
        Route::post('{catalog}', [Catalog::class, 'create'])->whereIn('catalog', ['definitions', 'templates']);
        Route::patch('{catalog}/{id}', [Catalog::class, 'update'])->whereIn('catalog', ['definitions', 'templates'])->whereUuid('id');
        Route::delete('{catalog}/{id}', [Catalog::class, 'delete'])->whereIn('catalog', ['definitions', 'drafts', 'templates'])->whereUuid('id');
        Route::put('drafts/{id}', [Catalog::class, 'saveDraft'])->whereUuid('id');
        Route::post('templates/{id}/install', [Catalog::class, 'install'])->whereUuid('id');
        Route::post('definitions/{id}/publish', [Catalog::class, 'publish'])->whereUuid('id');
        Route::post('definitions/{id}/start', [Execution::class, 'start'])->whereUuid('id');
        Route::post('instances/{id}/cancel', [Execution::class, 'cancel'])->whereUuid('id');
        Route::post('approvals/{id}/delegate', [Execution::class, 'delegate'])->whereUuid('id');
        Route::post('approvals/{id}/{decision}', [Execution::class, 'decide'])->whereUuid('id')->whereIn('decision', ['approve', 'reject']);
        Route::post('incidents/{id}/{command}', [Execution::class, 'recover'])->whereUuid('id')->whereIn('command', ['retry', 'skip', 'cancel']);
    });
});
