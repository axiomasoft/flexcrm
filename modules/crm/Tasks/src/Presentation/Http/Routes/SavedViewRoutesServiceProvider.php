<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Http\Routes;

use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TasksHttpBoundary;
use FlexCrm\Modules\Tasks\Presentation\Http\Controllers\ListSavedViewsController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class SavedViewRoutesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (!$this->app->routesAreCached()) {
            Route::get('/api/v1/views', ListSavedViewsController::class)
                ->middleware(['api', TasksHttpBoundary::class, 'throttle:api-read'])
                ->name('core.views.index');
        }
    }
}
