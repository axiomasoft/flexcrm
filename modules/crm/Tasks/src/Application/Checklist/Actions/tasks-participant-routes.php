<?php

declare(strict_types=1);

use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\ParticipantController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:api-write')->group(static function (): void {
    Route::post('{id}/coassignees', [ParticipantController::class, 'addCoassignee'])->whereUuid('id');
    Route::delete('{id}/coassignees/{user}', [ParticipantController::class, 'removeCoassignee'])->whereUuid(['id', 'user']);
    Route::post('{id}/watchers', [ParticipantController::class, 'addWatcher'])->whereUuid('id');
    Route::delete('{id}/watchers/{user}', [ParticipantController::class, 'removeWatcher'])->whereUuid(['id', 'user']);
    Route::post('{id}/checklist', [ParticipantController::class, 'addChecklistItem'])->whereUuid('id');
    Route::post('{id}/checklist/{item}/toggle', [ParticipantController::class, 'toggleChecklistItem'])->whereUuid(['id', 'item']);
    Route::delete('{id}/checklist/{item}', [ParticipantController::class, 'removeChecklistItem'])->whereUuid(['id', 'item']);
});
