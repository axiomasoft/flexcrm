<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Providers;

use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class ProjectsServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(Router $router): void
    {
        ProjectsEndpointCatalog::register($router, $this->app);
    }
}
