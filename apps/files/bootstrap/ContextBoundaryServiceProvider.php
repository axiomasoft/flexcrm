<?php

declare(strict_types=1);

namespace FlexCrm\Files;

use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\ServiceProvider;

final class ContextBoundaryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        FilesHttpTenantResolver::register($this->app);
    }

    public function boot(Kernel $kernel): void
    {
        CellHttpTenantAdmission::installMiddleware($kernel);
    }
}
