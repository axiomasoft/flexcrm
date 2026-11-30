<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Presentation\Snapshot;

use FlexCrm\Modules\Entitlements\Infrastructure\Wire\EntitlementsWireEndpoint;
use FlexCrm\Modules\Entitlements\Infrastructure\Wire\WireRouteRegistrar;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

final readonly class EntitlementsInternalWireController
{
    public function __construct(private EntitlementsWireEndpoint $endpoint) {}

    public static function routes(Router $router): void
    {
        WireRouteRegistrar::registerEntitlements($router);
    }

    public function __invoke(Request $request): Response
    {
        return $this->endpoint->handle($request);
    }
}
