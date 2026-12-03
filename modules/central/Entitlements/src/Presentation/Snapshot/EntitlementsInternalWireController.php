<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Presentation\Snapshot;

use FlexChassis\Wire\Server\WireRouteRegistrar;
use FlexCrm\Modules\Entitlements\Infrastructure\Wire\EntitlementsWireEndpoint;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

final readonly class EntitlementsInternalWireController
{
    public function __construct(private EntitlementsWireEndpoint $endpoint) {}

    public static function routes(Router $router): void
    {
        $prefix = EntitlementsWireEndpoint::PREFIX;
        WireRouteRegistrar::registerRoutes($router, self::class, [
            ['method' => 'GET', 'path' => $prefix.'{accountId}/snapshot', 'name' => 'cp.entitlements.get_signed_snapshot'],
            ['method' => 'POST', 'path' => $prefix.'sync-snapshot', 'name' => 'cp.entitlements.sync_snapshot'],
            ['method' => 'POST', 'path' => $prefix.'assign-vertical-slot', 'name' => 'cp.entitlements.assign_vertical_slot'],
        ]);
    }

    public function __invoke(Request $request): Response
    {
        return $this->endpoint->handle($request);
    }
}
