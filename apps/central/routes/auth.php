<?php

declare(strict_types=1);

use FlexCrm\Modules\Identity\Presentation\AuthenticateIdentity;
use FlexCrm\Modules\Identity\Presentation\CredentialsController;
use FlexCrm\Modules\Identity\Presentation\IdentityController;
use FlexCrm\Modules\Identity\Presentation\IdentityHttpBoundary;
use FlexCrm\Modules\Identity\Presentation\IdentityWireController;
use FlexCrm\Modules\Identity\Presentation\RegistrationController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->name('idp.')->controller(IdentityController::class)->group(static function (): void {
    Route::prefix('auth')->middleware([IdentityHttpBoundary::class, 'throttle:auth-login'])->group(static function (): void {
        Route::post('login', [CredentialsController::class, 'login'])->name('login');
        Route::post('two-factor-challenge', [CredentialsController::class, 'challenge'])->name('challenge');
    });
    Route::prefix('auth')->middleware([IdentityHttpBoundary::class.':any', 'throttle:auth-login'])->group(static function (): void {
        Route::post('register', [RegistrationController::class, 'register'])->name('register');
        Route::post('verify-email', [RegistrationController::class, 'verify'])->name('verify-email');
        Route::post('forgot-password', [CredentialsController::class, 'forgot'])->name('forgot');
        Route::post('reset-password', [CredentialsController::class, 'reset'])->name('reset');
        Route::post('refresh', 'refresh')->name('refresh');
    });
    Route::prefix('auth')->middleware([IdentityHttpBoundary::class.':any', AuthenticateIdentity::class.':any'])->group(static function (): void {
        Route::get('me', 'me')->middleware('throttle:api-read')->name('me');
        Route::post('logout', 'logout')->middleware('throttle:api-write')->name('logout');
        Route::post('logout-all', 'logoutAll')->middleware('throttle:api-write')->name('logout-all');
    });
    Route::post('auth/switch-role', 'switchRole')->middleware([IdentityHttpBoundary::class.':any',
        AuthenticateIdentity::class.':role-switch', 'throttle:api-write'])->name('switch-role');
    Route::middleware([IdentityHttpBoundary::class, AuthenticateIdentity::class])->group(static function (): void {
        Route::get('auth/accounts', 'accounts')->middleware('throttle:api-read')->name('accounts');
        Route::middleware('throttle:api-write')->group(static function (): void {
            Route::post('auth/switch-account', 'switchAccount')->name('switch-account');
            Route::post('auth/two-factor', [CredentialsController::class, 'enroll'])->name('two-factor');
            Route::delete('auth/two-factor', [CredentialsController::class, 'disableMfa'])->name('disable-two-factor');
            Route::put('auth/password', [CredentialsController::class, 'updatePassword'])->name('update-password');
            Route::get('auth/tokens', 'listTokens')->name('list-tokens');
            Route::post('auth/tokens', 'issueToken')->name('issue-token');
            Route::delete('auth/tokens', 'revokeToken')->name('revoke-token');
            Route::patch('identity/profile', 'updateProfile')->name('update-profile');
            Route::post('identity/invitations/accept', 'acceptInvitation')->name('accept-invitation');
        });
    });
});

foreach (IdentityWireController::OPERATIONS as $operation => $_mutates) {
    Route::post('/internal/v1/identity/'.$operation, IdentityWireController::class)
        ->name('cp.identity.'.str_replace('-', '_', $operation));
}
