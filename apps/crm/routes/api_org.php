<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureFeatureLicensed;
use App\Workspace\OfficeRuntime;
use App\Workspace\WorkspaceController;
use FlexCrm\Modules\Organization\Presentation\Http\Controllers\AuthContextController;
use FlexCrm\Modules\Organization\Presentation\Http\Controllers\AuthTokenController;
use FlexCrm\Modules\Organization\Presentation\Http\Controllers\CompanyController;
use FlexCrm\Modules\Organization\Presentation\Http\Controllers\DepartmentController;
use FlexCrm\Modules\Organization\Presentation\Http\Controllers\GlobalSearchController;
use FlexCrm\Modules\Organization\Presentation\Http\Controllers\InvitationController;
use FlexCrm\Modules\Organization\Presentation\Http\Controllers\MemberController;
use FlexCrm\Modules\Organization\Presentation\Http\Controllers\OrgSettingsController;
use FlexCrm\Modules\Organization\Presentation\Http\Controllers\ShellBootstrapController;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgHttpBoundary;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->name('org.')->middleware(['api', OrgHttpBoundary::class])->group(static function (): void {
    Route::middleware('throttle:api-read')->group(static function (): void {
        Route::get('auth/me', [AuthContextController::class, 'me'])->name('auth.me');
        Route::get('auth/accounts', [AuthContextController::class, 'accounts'])->name('auth.accounts');
        Route::get('auth/tokens', [AuthTokenController::class, 'index'])->name('tokens.index');
        Route::get('ui/bootstrap', ShellBootstrapController::class)->name('ui.bootstrap');
        Route::get('org/companies', [CompanyController::class, 'index'])->name('companies.index');
        Route::get('org/companies/tree', [CompanyController::class, 'tree'])->name('companies.tree');
        Route::get('org/companies/{id}', [CompanyController::class, 'show'])->name('companies.show');
        Route::get('org/departments', [DepartmentController::class, 'index'])->name('departments.index');
        Route::get('org/departments/tree', [DepartmentController::class, 'tree'])->name('departments.tree');
        Route::post('org/departments/change-preview', [DepartmentController::class, 'changePreview'])->name('departments.change_preview');
        Route::get('org/departments/{id}', [DepartmentController::class, 'show'])->name('departments.show');
        Route::get('org/departments/{id}/leadership', [MemberController::class, 'leadership'])->name('departments.leadership');
        Route::get('org/invitations', [InvitationController::class, 'index'])->name('invitations.index');
        Route::get('org/invitations/role-options', [InvitationController::class, 'roleOptions'])->name('invitations.role_options');
        Route::post('org/members/{userId}/removal-preview', [MemberController::class, 'removalPreview'])->name('members.removal_preview');
        Route::get('org/users', [MemberController::class, 'index'])->name('users.index');
        Route::get('org/settings', [OrgSettingsController::class, 'show'])->name('settings.show');
        Route::get('search', GlobalSearchController::class)->name('search');
    });

    Route::middleware('throttle:api-write')->group(static function (): void {
        Route::post('auth/switch-account', [AuthContextController::class, 'switchAccount'])->name('auth.switch');
        Route::post('auth/tokens', [AuthTokenController::class, 'store'])->name('tokens.store');
        Route::delete('auth/tokens/{tokenId}', [AuthTokenController::class, 'destroy'])->name('tokens.destroy');
        Route::post('org/companies', [CompanyController::class, 'store'])
            ->middleware(EnsureFeatureLicensed::class)->name('companies.store');
        Route::patch('org/companies/{id}', [CompanyController::class, 'update'])->name('companies.update');
        Route::post('org/companies/{id}/members', [CompanyController::class, 'addMember'])->name('companies.members.add');
        Route::delete('org/companies/{id}/members', [CompanyController::class, 'removeMember'])->name('companies.members.remove');
        Route::post('org/departments', [DepartmentController::class, 'store'])->name('departments.store');
        Route::patch('org/departments/{id}', [DepartmentController::class, 'update'])->name('departments.update');
        Route::post('org/departments/{id}/members', [DepartmentController::class, 'changeMember'])->name('departments.members.add');
        Route::patch('org/departments/{id}/members', [DepartmentController::class, 'changeMember'])->name('departments.members.update');
        Route::delete('org/departments/{id}/members', [DepartmentController::class, 'changeMember'])->name('departments.members.remove');
        Route::post('org/departments/{id}/transfer-member', [MemberController::class, 'transferDepartmentMember'])->name('departments.transfer_member');
        Route::post('org/invitations/{id}/resend', [InvitationController::class, 'resend'])->name('invitations.resend');
        Route::delete('org/invitations/{id}', [InvitationController::class, 'destroy'])->name('invitations.revoke');
        Route::post('org/invitations', [InvitationController::class, 'store'])->name('invitations.store');
        Route::delete('org/members/{userId}', [MemberController::class, 'destroy'])->name('members.destroy');
        Route::post('org/seats/reconcile', [MemberController::class, 'reconcile'])->name('seats.reconcile');
        Route::patch('org/settings', [OrgSettingsController::class, 'update'])->name('settings.update');
    });
});

// The development stack composes the owner adapters in process, with separate verified database roles.
if (OfficeRuntime::enabled(app())) {
    foreach (['ownership/acquire', 'ownership/renew', 'commands/next', 'commands/settle'] as $operation) {
        Route::post('/internal/v1/collaboration/hub/'.$operation, [WorkspaceController::class, 'hub'])
            ->defaults('operation', $operation)->name('vaulter.v1.collaboration.hub.'.str_replace('/', '.', $operation));
    }
    Route::post('/internal/v1/collaboration/hub/{operation}', [WorkspaceController::class, 'hub'])
        ->where('operation', 'authenticate|load|append|renew|recheck|compaction/lease|checkpoint');
    Route::middleware(['api', OrgHttpBoundary::class])->prefix('api/v1/ui/workspace')->group(static function (): void {
        Route::get('/', WorkspaceController::class)->middleware('throttle:api-read');
        foreach (['view', 'threads', 'thread', 'drive', 'download', 'document-session', 'document-info', 'document-comments'] as $action) {
            Route::post($action, WorkspaceController::class)
                ->defaults('action', $action)->middleware('throttle:api-read');
        }
        Route::post('/{action}', WorkspaceController::class)
            ->whereIn('action', ['send', 'folder', 'document', 'document-rename', 'document-comment', 'document-reply', 'document-resolve', 'document-ai', 'upload', WorkspaceController::PROJECT, 'member', 'employee', 'assignment',
                'department', 'department-member', WorkspaceController::TASK, 'transition'])
            ->middleware('throttle:api-write');
    });
}
