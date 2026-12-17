<?php

declare(strict_types=1);

namespace FlexCrm\Feed;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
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
 * Registers verified tenant runtime, pre-boundary admission, and ContextRequestBoundary for apps/feed.
 */
final class FeedTenantBoundaryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach (['database.tenant_route_keys' => 'TENANT_ROUTE_PUBLIC_KEYS', 'feed.surface_read_keys' => 'FEED_SURFACE_READ_PUBLIC_KEYS'] as $setting => $env) {
            $keys = (new JcsCanonicalizer())->canonicalize(env($env, '{}'), zeroFloat: true);
            $this->app['config']->set($setting, json_decode($keys, true, 4, JSON_THROW_ON_ERROR));
        }
        $this->app->singleton(FeedPublicationScopeFacility::RUNTIME, static fn (Application $app): TenantRuntime => CellTenantRuntimeFactory::buildRuntime(
            static fn () => FeedHttpTenantResolver::deployedBinding($app),
            $app->make(FeedPublicationScopeFacility::class)->database(...),
            FeedPublicationScopeFacility::declaration($app),
        ));

        $this->app->singleton(TenantRuntime::class, static fn (Application $app): TenantRuntime => CellTenantRuntimeFactory::buildRuntime(
            static fn () => FeedHttpTenantResolver::deployedBinding($app),
        ));

        $this->app->singleton(CellHttpTenantAdmission::class, static fn (Application $app): CellHttpTenantAdmission => new CellHttpTenantAdmission(
            static fn () => FeedHttpTenantResolver::deployedBinding($app),
            static fn (Request $request): ?array => FeedHttpTenantResolver::wireRoute($app, $request),
            static fn (Request $request, $deployed): ?Selection => FeedHttpTenantResolver::principalSelection($app, $request, $deployed),
        ));

        $this->app->singleton(ContextRequestBoundary::class, static fn (Application $app): ContextRequestBoundary => CellTenantRuntimeFactory::buildBoundary(
            $app->make(TenantRuntime::class),
            $app,
            static fn (Request $request): Selection => CellHttpTenantAdmission::resolveSelection($request, $app, 'feed.tenancy.http_admission'),
        ));
    }

    public function boot(Kernel $kernel): void
    {
        CellHttpTenantAdmission::installMiddleware($kernel);
    }
}
