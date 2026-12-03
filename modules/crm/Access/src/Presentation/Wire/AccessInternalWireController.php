<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Presentation\Wire;

use FlexCrm\Modules\Access\Infrastructure\Wire\AccessWireEndpoint;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class AccessInternalWireController
{
    public const array ROUTES = AccessWireEndpoint::ROUTES;

    public function __construct(private AccessWireEndpoint $endpoint) {}

    public function __invoke(Request $request): Response
    {
        return $this->endpoint->handle($request);
    }
}
