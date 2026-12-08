<?php

declare(strict_types=1);

namespace FlexCrm\Central\Providers;

use FlexCrm\Central\Tenancy\CentralContextResolver;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Tenant\Runtime\SafeTenantRuntime;

final class ContextBoundaryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantRuntime::class, static function (): TenantRuntime {
            return new SafeTenantRuntime(new CentralContextResolver(), (new CompositionBuilder([
                'central' => [
                    'version' => 1,
                    'modes' => ['central'],
                ],
            ], []))->compile());
        });

        $this->app->singleton(ContextRequestBoundary::class, static function ($app): ContextRequestBoundary {
            return new ContextRequestBoundary(
                $app->make(TenantRuntime::class),
                $app,
                static fn (Request $request): Selection => Selection::central(new ProfileRef('central', 1)),
            );
        });
    }
}
