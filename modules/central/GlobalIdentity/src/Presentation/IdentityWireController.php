<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Presentation;

use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityWireEndpoint;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class IdentityWireController
{
    public const OPERATIONS = IdentityWireEndpoint::OPERATIONS;

    public function __construct(private IdentityWireEndpoint $endpoint) {}

    public function __invoke(Request $request): Response
    {
        return $this->endpoint->handle($request);
    }
}
