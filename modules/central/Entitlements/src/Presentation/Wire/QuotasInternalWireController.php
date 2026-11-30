<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Presentation\Wire;

use FlexCrm\Modules\Entitlements\Infrastructure\Wire\QuotasWireEndpoint;
use FlexCrm\Modules\Entitlements\Infrastructure\Wire\WireRouteRegistrar;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

final readonly class QuotasInternalWireController
{
    public function __construct(private QuotasWireEndpoint $endpoint) {}

    public static function routes(Router $router): void
    {
        WireRouteRegistrar::registerQuotas($router);
    }

    public function __invoke(Request $request): Response
    {
        return $this->endpoint->handle($request);
    }
}
