<?php

declare(strict_types=1);

namespace FlexCrm\Box\ControlPlane;

use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Operations\Bus\BusInTransactionGuard;
use Illuminate\Database\DatabaseManager;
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
        $this->app->singleton(BoxLocalOperationExecutor::class, static function ($app): BoxLocalOperationExecutor {
            if ($app->bound(BusInTransactionGuard::class)) {
                $guard = $app->make(BusInTransactionGuard::class);
            } elseif ($app->bound(DatabaseManager::class)) {
                $guard = new BusInTransactionGuard(
                    static fn (): array => array_values($app->make(DatabaseManager::class)->getConnections()),
                    topology: RuntimeTopology::ModularBox,
                );
            } else {
                $guard = new BusInTransactionGuard(topology: RuntimeTopology::ModularBox);
            }

            return new BoxLocalOperationExecutor(
                $app->make(BoxOperationRoleResolver::class),
                $guard,
            );
        });
    }
}
