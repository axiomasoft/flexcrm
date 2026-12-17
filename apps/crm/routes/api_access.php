<?php

declare(strict_types=1);

use FlexCrm\Modules\Access\Presentation\Http\Controllers\AccessAuditController;
use FlexCrm\Modules\Access\Presentation\Http\Controllers\AccessExplainController;
use FlexCrm\Modules\Access\Presentation\Http\Controllers\AssignmentController;
use FlexCrm\Modules\Access\Presentation\Http\Controllers\RoleController;
use FlexCrm\Modules\Access\Presentation\Http\Controllers\SwitchRoleController;
use FlexCrm\Modules\Access\Presentation\Http\Middleware\EnforceActiveRoleConsistency;
use FlexCrm\Modules\Access\Presentation\Http\Requests\AccessHttp;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->name('access.')->middleware(['api', AccessHttp::class])->group(static function (): void {
    Route::post('auth/switch-role', SwitchRoleController::class)->middleware('throttle:api-write')->name('switch_role');

    Route::prefix('access')->middleware(EnforceActiveRoleConsistency::class)->group(static function (): void {
        Route::middleware('throttle:api-read')->group(static function (): void {
            Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
            Route::get('roles/{id}', [RoleController::class, 'show'])->name('roles.show');
            Route::get('assignments', [AssignmentController::class, 'index'])->name('assignments.index');
            Route::get('effective-permissions', [AccessExplainController::class, 'effective'])->name('effective_permissions');
            Route::get('explain', AccessExplainController::class)->name('explain');
            Route::get('audit', AccessAuditController::class)->name('audit');
        });
        Route::middleware('throttle:api-write')->group(static function (): void {
            Route::post('roles/{id}/clone', [RoleController::class, 'clone'])->name('roles.clone');
            Route::put('roles/{id}/permissions', [RoleController::class, 'permissions'])->name('roles.permissions');
            Route::delete('roles/{id}', [RoleController::class, 'archive'])->name('roles.archive');
            Route::post('assignments/preview', [AssignmentController::class, 'preview'])->name('assignments.preview');
            Route::post('assignments', [AssignmentController::class, 'store'])->name('assignments.store');
            Route::delete('assignments', [AssignmentController::class, 'destroy'])->name('assignments.destroy');
        });
    });
});
