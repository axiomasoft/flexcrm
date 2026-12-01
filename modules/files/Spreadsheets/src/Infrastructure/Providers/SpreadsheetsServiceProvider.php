<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Providers;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\SpreadsheetsBindings;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class SpreadsheetsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SpreadsheetsBindings::register($this->app);
    }

    public function boot(TenantSqlGuard $guard, Router $router, Application $app): void
    {
        SpreadsheetsBindings::boot($guard, $router, $app);
    }
}
