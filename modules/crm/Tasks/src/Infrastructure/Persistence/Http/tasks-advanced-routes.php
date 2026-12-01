<?php

declare(strict_types=1);

use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TaskDependencyController;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TaskRecurrenceController;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TasksHttpBoundary;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TaskTemplateController;
use FlexCrm\Modules\Tasks\Presentation\Http\Controllers\ListTaskConfigurationController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/tasks')->middleware(['api', TasksHttpBoundary::class])->group(static function (): void {
    Route::middleware('throttle:api-read')->group(static function (): void {
        Route::get('templates', [ListTaskConfigurationController::class, 'templates']);
        Route::get('recurrence', [ListTaskConfigurationController::class, 'recurrence']);
        Route::get('templates/{id}', [TaskTemplateController::class, 'show'])->whereUuid('id');
        Route::get('recurrence/{id}', [TaskRecurrenceController::class, 'show'])->whereUuid('id');
    });
    Route::middleware('throttle:api-write')->group(static function (): void {
        Route::post('{id}/dependencies', [TaskDependencyController::class, 'store'])->whereUuid('id');
        Route::delete('{id}/dependencies/{successor}', [TaskDependencyController::class, 'destroy'])->whereUuid(['id', 'successor']);
        Route::post('templates', [TaskTemplateController::class, 'store']);
        Route::patch('templates/{id}', [TaskTemplateController::class, 'update'])->whereUuid('id');
        Route::delete('templates/{id}', [TaskTemplateController::class, 'destroy'])->whereUuid('id');
        Route::post('templates/{id}/instantiate', [TaskTemplateController::class, 'instantiate'])->whereUuid('id');
        Route::post('recurrence', [TaskRecurrenceController::class, 'store']);
        Route::patch('recurrence/{id}', [TaskRecurrenceController::class, 'update'])->whereUuid('id');
        Route::delete('recurrence/{id}', [TaskRecurrenceController::class, 'destroy'])->whereUuid('id');
    });
});
