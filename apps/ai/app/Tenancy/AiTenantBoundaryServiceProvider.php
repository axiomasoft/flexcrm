<?php

declare(strict_types=1);

namespace FlexCrm\Ai\Tenancy;

use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Runtime\Tenancy\CellTenantRuntimeFactory;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Selection;
use Tenant\Laravel\Http\ContextRequestBoundary;

/**
 * Registers verified tenant runtime, pre-boundary admission, and ContextRequestBoundary for apps/ai.
 */
final class AiTenantBoundaryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantRuntime::class, static fn (Application $app): TenantRuntime => CellTenantRuntimeFactory::buildRuntime(
            static fn () => AiHttpTenantResolver::deployedBinding($app),
        ));

        $this->app->singleton(CellHttpTenantAdmission::class, static fn (Application $app): CellHttpTenantAdmission => new CellHttpTenantAdmission(
            static fn () => AiHttpTenantResolver::deployedBinding($app),
            static fn (Request $request): ?array => AiHttpTenantResolver::wireRoute($app, $request),
            static fn (Request $request, $deployed): ?Selection => AiHttpTenantResolver::principalSelection($app, $request, $deployed),
        ));

        $this->app->singleton(ContextRequestBoundary::class, static fn (Application $app): ContextRequestBoundary => CellTenantRuntimeFactory::buildBoundary(
            $app->make(TenantRuntime::class),
            $app,
            static fn (Request $request): Selection => CellHttpTenantAdmission::resolveSelection($request, $app, 'ai.tenancy.http_admission'),
        ));
    }

    public function boot(Kernel $kernel): void
    {
        CellHttpTenantAdmission::installMiddleware($kernel);
    }
}
