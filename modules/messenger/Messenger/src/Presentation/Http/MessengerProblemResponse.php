<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Http\{ProblemProjector, ProblemProjectorConfig};
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

final class MessengerProblemResponse
{
    public static function register(Handler $handler): void
    {
        $handler->renderable(static fn (DomainProblem $problem, Request $request): Response => self::render($problem, $request));
    }

    public static function render(DomainProblem $problem, ?Request $request = null): Response
    {
        $projector = new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:'));
        $traceId = (string) ($request?->headers->get('traceparent') ?: Uuid::uuid7()->toString());

        return $projector->toRestResponse($problem, $traceId, $request?->getPathInfo());
    }
}
