<?php

declare(strict_types=1);

namespace FlexCrm\Feed;

use Flex\Runtime\ConnectionHygiene;
use Flex\Runtime\Tenancy\ActiveScopeParticipant;
use Flex\Runtime\Tenancy\CellHttpTenantAdmission;
use Flex\Runtime\Tenancy\CellTenantRuntimeFactory;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as LaravelKernel;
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
        $this->app->singleton(FeedPublicationScope::RUNTIME, static fn (Application $app): TenantRuntime => CellTenantRuntimeFactory::buildRuntime(
            static fn () => FeedHttpTenantResolver::deployedBinding($app),
            $app->make(FeedPublicationScope::class)->database(...),
            ActiveScopeParticipant::declaration(
                'flexcrm:feed-scope',
                $app,
                $app->make(ConnectionHygiene::class),
                FeedPublicationScope::validate(...),
                FeedPublicationScope::FRAME,
            ),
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
        if ($kernel instanceof LaravelKernel) {
            $kernel->prependMiddleware(FeedAdmission::class);
        }
    }
}
