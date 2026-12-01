<?php

declare(strict_types=1);

use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\PlanningController;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TaskController;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TasksHttpBoundary;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/tasks')->middleware(['api', TasksHttpBoundary::class])->group(static function (): void {
    Route::middleware('throttle:api-read')->group(static function (): void {
        Route::get('tasks', [TaskController::class, 'index']);
        Route::get('tasks/{id}', [TaskController::class, 'show'])->whereUuid('id');
        Route::get('kpi/performance', [TaskController::class, 'kpiPerformance']);
        Route::get('projects', [PlanningController::class, 'listProjects']);
        Route::get('projects/{id}', [PlanningController::class, 'showProject'])->whereUuid('id');
        Route::get('stages', [PlanningController::class, 'listStages']);
        Route::get('stages/{id}', [PlanningController::class, 'showStage'])->whereUuid('id');
        Route::get('sprints', [PlanningController::class, 'listSprints']);
        Route::get('sprints/{id}', [PlanningController::class, 'showSprint'])->whereUuid('id');
        Route::get('task-types', [PlanningController::class, 'listTaskTypes']);
        Route::get('task-types/{id}', [PlanningController::class, 'showTaskType'])->whereUuid('id');
    });
    Route::middleware('throttle:api-write')->group(static function (): void {
        Route::post('tasks', [TaskController::class, 'store']);
        Route::patch('tasks/{id}', [TaskController::class, 'update'])->whereUuid('id');
        Route::delete('tasks/{id}', [TaskController::class, 'destroy'])->whereUuid('id');
        Route::post('{id}/start', [TaskController::class, 'start'])->whereUuid('id');
        Route::post('{id}/pause', [TaskController::class, 'pause'])->whereUuid('id');
        Route::post('{id}/resume', [TaskController::class, 'resume'])->whereUuid('id');
        Route::post('{id}/submit', [TaskController::class, 'submit'])->whereUuid('id');
        Route::post('{id}/accept', [TaskController::class, 'accept'])->whereUuid('id');
        Route::post('{id}/reject', [TaskController::class, 'reject'])->whereUuid('id');
        Route::post('{id}/complete', [TaskController::class, 'complete'])->whereUuid('id');
        Route::post('{id}/cancel', [TaskController::class, 'cancel'])->whereUuid('id');
        Route::post('{id}/timers/start', [TaskController::class, 'startTimer'])->whereUuid('id');
        Route::post('{id}/timers/stop', [TaskController::class, 'stopTimer'])->whereUuid('id');
        Route::post('projects', [PlanningController::class, 'createProject']);
        Route::patch('projects/{id}', [PlanningController::class, 'updateProject'])->whereUuid('id');
        Route::delete('projects/{id}', [PlanningController::class, 'deleteProject'])->whereUuid('id');
        Route::post('stages', [PlanningController::class, 'createStage']);
        Route::patch('stages/{id}', [PlanningController::class, 'updateStage'])->whereUuid('id');
        Route::delete('stages/{id}', [PlanningController::class, 'deleteStage'])->whereUuid('id');
        Route::post('sprints', [PlanningController::class, 'createSprint']);
        Route::patch('sprints/{id}', [PlanningController::class, 'updateSprint'])->whereUuid('id');
        Route::delete('sprints/{id}', [PlanningController::class, 'deleteSprint'])->whereUuid('id');
        Route::post('task-types', [PlanningController::class, 'createTaskType']);
        Route::patch('task-types/{id}', [PlanningController::class, 'updateTaskType'])->whereUuid('id');
        Route::delete('task-types/{id}', [PlanningController::class, 'deleteTaskType'])->whereUuid('id');
    });
    require __DIR__.'/../Checklist/Actions/tasks-participant-routes.php';
});
