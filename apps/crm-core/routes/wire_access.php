<?php

declare(strict_types=1);

use FlexCrm\Modules\AccessControl\Presentation\Wire\AccessInternalWireController;
use Illuminate\Support\Facades\Route;

foreach (AccessInternalWireController::ROUTES as $path => $operation) {
    Route::post('/internal/v1/access/'.$path, AccessInternalWireController::class)->name('crm-core.access.'.$operation);
}
