<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Http;

use FlexCrm\Modules\Audit\Infrastructure\Transport\AppendAuditWireEndpoint;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class AppendAuditWireController
{
    public function __construct(private AppendAuditWireEndpoint $endpoint) {}

    public function __invoke(Request $request): Response
    {
        return ($this->endpoint)($request);
    }
}
