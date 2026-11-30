<?php

declare(strict_types=1);

use FlexCrm\Modules\OrgStructure\Presentation\Wire\OrgInternalWireController;
use Illuminate\Support\Facades\Route;

foreach (OrgInternalWireController::ROUTES as $slug => [$name]) {
    Route::post('/internal/v1/org/'.$slug, OrgInternalWireController::class)->name('crm-core.org.'.$name);
}
