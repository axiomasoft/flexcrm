<?php

declare(strict_types=1);

use FlexCrm\Modules\GlobalIdentity\Presentation\IdentityHttpBoundary;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Controllers\CsrfCookieController;

Route::get('/sanctum/csrf-cookie', [CsrfCookieController::class, 'show'])
    ->middleware(IdentityHttpBoundary::class)->name('idp.csrf-cookie');
