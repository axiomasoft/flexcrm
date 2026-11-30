<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Wire;

use Illuminate\Routing\Router;

final class WireRouteRegistrar
{
    private const string ENTITLEMENTS_CONTROLLER = 'FlexCrm\\Modules\\Entitlements\\Presentation\\Snapshot\\EntitlementsInternalWireController';
    private const string QUOTAS_CONTROLLER = 'FlexCrm\\Modules\\Entitlements\\Presentation\\Wire\\QuotasInternalWireController';

    public static function registerAll(Router $router): void
    {
        self::registerEntitlements($router);
        self::registerQuotas($router);
    }

    public static function registerEntitlements(Router $router): void
    {
        $prefix = EntitlementsWireEndpoint::PREFIX;
        $router->get($prefix.'{accountId}/snapshot', self::ENTITLEMENTS_CONTROLLER)->name('cp.entitlements.get_signed_snapshot');
        $router->post($prefix.'sync-snapshot', self::ENTITLEMENTS_CONTROLLER)->name('cp.entitlements.sync_snapshot');
        $router->post($prefix.'assign-vertical-slot', self::ENTITLEMENTS_CONTROLLER)->name('cp.entitlements.assign_vertical_slot');
    }

    public static function registerQuotas(Router $router): void
    {
        foreach (QuotasWireEndpoint::OPERATIONS as $path => $name) {
            $router->post($path, self::QUOTAS_CONTROLLER)->name($name);
        }
    }
}
