<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Erasure;

use FlexCrm\Modules\Messenger\Infrastructure\Erasure\EraseSubjectWireEndpoint;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class EraseSubjectWireController
{
    public const string PATH = EraseSubjectWireEndpoint::PATH;

    public function __construct(private EraseSubjectWireEndpoint $endpoint) {}

    public function __invoke(Request $request): Response
    {
        return $this->endpoint->handle($request);
    }
}
