<?php

declare(strict_types=1);

namespace FlexCrm\Box\ControlPlane;

use Illuminate\Support\ServiceProvider;

final class BoxControlPlaneServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantBindingVerifier::class, static fn (): TenantBindingVerifier => new TenantBindingVerifier());
        $this->app->singleton(BoxOperationRoleResolver::class, static function ($app): BoxOperationRoleResolver {
            $cmsEnabled = (bool) $app->make('config')->get('box.cms_enabled', false);

            return new BoxOperationRoleResolver($cmsEnabled);
        });
        $this->app->singleton(BoxLocalOperationExecutor::class, static fn ($app): BoxLocalOperationExecutor => new BoxLocalOperationExecutor(
            $app->make(BoxOperationRoleResolver::class),
        ));
    }
}
